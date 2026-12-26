<?php

use App\Enums\ActorType;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\ReceiptStatus;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PaymentReceipt;
use App\Models\User;
use App\Services\Orders\OrderStateMachine;
use App\Support\ImageUrls;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $this->withHeader('Accept-Language', '');
    Storage::fake('local');
    $this->customer = User::factory()->customer()->create();
    $this->withToken($this->customer->createToken('store', ['store'])->plainTextToken);
});

function myOrder(OrderStatus $status = OrderStatus::PendingConfirmation, array $attributes = []): Order
{
    return Order::factory()->for(test()->customer)->create(['status' => $status, ...$attributes]);
}

it('lists my orders only, newest first, with their piece count', function () {
    $old = myOrder(attributes: ['submitted_at' => now()->subDay()]);
    $new = myOrder();
    OrderItem::factory()->for($new)->create(['qty' => 2]);
    OrderItem::factory()->for($new)->create(['qty' => 3]);
    Order::factory()->create();

    $this->getJson('/api/v1/orders')
        ->assertOk()
        ->assertJsonPath('meta.total', 2)
        ->assertJsonPath('data.0.number', $new->number)
        ->assertJsonPath('data.0.item_count', 5)
        ->assertJsonPath('data.0.line_count', 2)
        ->assertJsonPath('data.0.status', 'PENDING_CONFIRMATION')
        ->assertJsonPath('data.1.number', $old->number)
        ->assertJsonPath('data.1.item_count', 0)
        ->assertJsonPath('data.1.thumbnails', []);
});

it('only shows pictures from the first three lines of each order', function () {
    foreach ([myOrder(), myOrder()] as $order) {
        foreach (['first', null, 'third', 'fourth'] as $image) {
            OrderItem::factory()->for($order)->create(['image_path' => $image]);
        }
    }

    $response = $this->getJson('/api/v1/orders')->assertOk();
    foreach ([0, 1] as $index) {
        $response->assertJsonPath("data.$index.line_count", 4)
            ->assertJsonPath("data.$index.thumbnails", [
                ImageUrls::fromBase('first'),
                ImageUrls::fromBase('third'),
            ]);
    }
});

it('shows my order with a timeline that names no one', function () {
    $order = myOrder(OrderStatus::PendingReceiptReview, ['payment_method' => PaymentMethod::Shamcash]);
    PaymentReceipt::factory()->for($order)->create();
    $admin = User::factory()->staff()->create(['name' => 'موظف سري']);
    app(OrderStateMachine::class)->confirm($order, $admin);

    $response = $this->getJson("/api/v1/orders/{$order->number}")
        ->assertOk()
        ->assertJsonPath('data.status', 'CONFIRMED')
        ->assertJsonPath('data.timeline.0.to_status', 'CONFIRMED')
        ->assertJsonPath('data.timeline.0.reason', null)
        ->assertJsonPath('data.receipts.0.status', 'accepted')
        ->assertJsonPath('data.can_cancel', false);

    expect($response->json('data.timeline.0'))->toHaveKeys(['from_status', 'to_status', 'reason', 'at'])->not->toHaveKey('actor_type')
        ->and($response->getContent())->not->toContain('موظف سري')->not->toContain('receipts/');
});

it('hides another user\'s order and receipt', function () {
    $theirs = Order::factory()->create();
    $receipt = PaymentReceipt::factory()->for($theirs)->create();

    $this->getJson("/api/v1/orders/{$theirs->number}")->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');
    $this->postJson("/api/v1/orders/{$theirs->number}/cancel", ['reason' => 'x'])->assertNotFound();
    $this->getJson("/api/v1/orders/{$theirs->number}/receipts/{$receipt->id}")->assertNotFound();
    $this->getJson('/api/v1/orders/'.myOrder()->number."/receipts/{$receipt->id}")->assertNotFound();
});

describe('cancel', function () {
    it('cancels an order awaiting confirmation', function () {
        $order = myOrder();

        $this->postJson("/api/v1/orders/{$order->number}/cancel", ['reason' => 'غيرت رأيي'])
            ->assertOk()
            ->assertJsonPath('data.status', 'CANCELLED')
            ->assertJsonPath('data.cancelled_by', 'customer')
            ->assertJsonPath('data.cancel_reason', 'غيرت رأيي')
            ->assertJsonPath('data.timeline.0.reason', 'غيرت رأيي')
            ->assertJsonPath('data.can_cancel', false)
            ->assertJsonPath('data.refund_notice', false);
    });

    it('refuses a confirmed order', function () {
        $order = myOrder(OrderStatus::Confirmed);

        $this->postJson("/api/v1/orders/{$order->number}/cancel", ['reason' => 'x'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'STATE_CONFLICT')
            ->assertJsonPath('details.current_status', 'CONFIRMED');
    });

    it('needs a reason', function () {
        $this->postJson('/api/v1/orders/'.myOrder()->number.'/cancel', ['reason' => ''])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('reason', 'details');
    });

    it('shows the refund notice once a paid ShamCash order is cancelled by the panel', function () {
        $order = myOrder(OrderStatus::Confirmed, ['payment_method' => PaymentMethod::Shamcash]);
        PaymentReceipt::factory()->for($order)->create(['status' => ReceiptStatus::Accepted]);
        app(OrderStateMachine::class)->cancel($order, ActorType::Admin, User::factory()->staff()->create(), 'نفد المنتج');

        $this->getJson("/api/v1/orders/{$order->number}")
            ->assertOk()
            ->assertJsonPath('data.cancelled_by', 'admin')
            ->assertJsonPath('data.refund_notice', true);
    });
});

describe('receipts', function () {
    it('takes a new receipt after a rejection', function () {
        $order = myOrder(OrderStatus::PendingReceiptReview, ['payment_method' => PaymentMethod::Shamcash]);
        PaymentReceipt::factory()->for($order)->create();
        app(OrderStateMachine::class)->rejectReceipt($order, User::factory()->staff()->create(), 'الصورة غير واضحة');

        $this->getJson("/api/v1/orders/{$order->number}")
            ->assertJsonPath('data.can_upload_receipt', true)
            ->assertJsonPath('data.timeline.0.reason', 'الصورة غير واضحة')
            ->assertJsonPath('data.receipts.0.reject_reason', 'الصورة غير واضحة');

        $this->post("/api/v1/orders/{$order->number}/receipts", ['receipt' => UploadedFile::fake()->image('r.jpg', 300, 300)], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.status', 'PENDING_RECEIPT_REVIEW')
            ->assertJsonCount(2, 'data.receipts')
            ->assertJsonPath('data.receipts.1.status', 'pending')
            ->assertJsonPath('data.can_upload_receipt', false);
    });

    it('refuses a receipt outside RECEIPT_REJECTED and keeps no file', function () {
        $order = myOrder(OrderStatus::PendingReceiptReview, ['payment_method' => PaymentMethod::Shamcash]);

        $this->post("/api/v1/orders/{$order->number}/receipts", ['receipt' => UploadedFile::fake()->image('r.jpg', 300, 300)], ['Accept' => 'application/json'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'STATE_CONFLICT');

        expect(Storage::disk('local')->allFiles())->toBe([])->and($order->receipts()->count())->toBe(0);
    });

    it('gives a five-minute signed link to my receipt', function () {
        $order = myOrder(OrderStatus::PendingReceiptReview, ['payment_method' => PaymentMethod::Shamcash]);
        $receipt = PaymentReceipt::factory()->for($order)->create(['path' => 'receipts/r.jpg']);
        Storage::disk('local')->put('receipts/r.jpg', 'image');

        $response = $this->getJson("/api/v1/orders/{$order->number}/receipts/{$receipt->id}")
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private');
        $url = $response->json('data.url');

        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => ''])->get($url)->assertOk();

        $this->travel(6)->minutes();
        $this->get($url)->assertForbidden();
    });
});

it('needs a store token', function () {
    $this->app['auth']->forgetGuards();
    $this->withHeaders(['Authorization' => ''])->getJson('/api/v1/orders')->assertUnauthorized();
});
