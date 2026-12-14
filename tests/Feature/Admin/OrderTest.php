<?php

use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentMethod;
use App\Enums\UserStatus;
use App\Models\AuditLog;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\PaymentReceipt;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Smartlife\Locations\Models\Governorate;

beforeEach(function () {
    $this->withHeader('Accept-Language', '');
    $this->customer = User::factory()->customer()->create(['phone' => '+963944123456']);
});

function panelAs(string $type): User
{
    $admin = User::factory()->{$type}()->create(['name' => $type === 'owner' ? 'المالك' : 'سارة الموظفة']);
    test()->withToken($admin->createToken('admin', ['admin'])->plainTextToken);

    return $admin;
}

function panelOrder(OrderStatus $status = OrderStatus::PendingConfirmation, array $attributes = []): Order
{
    return Order::factory()->for(test()->customer)->create(['status' => $status, ...$attributes]);
}

describe('list', function () {
    it('filters by each field', function (Order $match, array $query) {
        panelAs('staff');
        Order::factory()->create(['submitted_at' => now()->subYear()]);

        $this->getJson(route('admin.orders.index', $query))
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $match->id)
            ->assertJsonPath('data.0.customer_phone', $match->customer_phone);
    })->with([
        'status' => [fn () => panelOrder(OrderStatus::Preparing), fn () => ['status' => 'PREPARING']],
        'type' => [fn () => panelOrder(attributes: ['type' => OrderType::Wholesale]), fn () => ['type' => 'wholesale']],
        'payment method' => [fn () => panelOrder(attributes: ['payment_method' => PaymentMethod::Shamcash]), fn () => ['payment_method' => 'shamcash']],
        'governorate' => [fn () => panelOrder(attributes: ['governorate_id' => Governorate::factory()->create(['id' => 9001])->id]), fn () => ['governorate_id' => 9001]],
        'user' => [fn () => panelOrder(), fn () => ['user_id' => test()->customer->id]],
        'number in any case' => [fn () => panelOrder(), fn () => ['q' => strtolower(Order::where('user_id', test()->customer->id)->value('number'))]],
        'name' => [fn () => panelOrder(attributes: ['customer_name' => 'سامر الخطيب']), fn () => ['q' => 'الخطيب']],
        'local phone' => [fn () => panelOrder(attributes: ['customer_phone' => '+963944123456']), fn () => ['q' => '0944 123 456']],
        'Damascus dates' => [fn () => panelOrder(attributes: ['submitted_at' => '2026-12-06 22:30:00']), fn () => ['from' => '2026-12-07', 'to' => '2026-12-07']],
    ]);

    it('reads the end date to the end of the Damascus day', function () {
        panelAs('staff');
        panelOrder(attributes: ['submitted_at' => '2026-12-07 21:30:00']);

        $this->getJson(route('admin.orders.index', ['to' => '2026-12-07']))->assertJsonPath('meta.total', 0);
        $this->getJson(route('admin.orders.index', ['to' => '2026-12-08']))->assertJsonPath('meta.total', 1);
    });

    it('filters by several statuses at once', function () {
        panelAs('staff');
        $confirmed = panelOrder(OrderStatus::Confirmed);
        $preparing = panelOrder(OrderStatus::Preparing);
        panelOrder(OrderStatus::OutForDelivery);

        $response = $this->getJson('/api/v1/admin/orders?status[]=CONFIRMED&status[]=PREPARING')
            ->assertOk()
            ->assertJsonPath('meta.total', 2);

        expect(collect($response->json('data'))->pluck('id')->sort()->values()->all())->toBe([$confirmed->id, $preparing->id]);
    });

    it('refuses an unknown status in the list', function () {
        panelAs('staff');

        $this->getJson('/api/v1/admin/orders?status[]=CONFIRMED&status[]=SHIPPED')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status.1'], 'details');
    });

    it('counts each status for the same filters, the status filter aside', function () {
        panelAs('staff');
        panelOrder(OrderStatus::PendingConfirmation);
        panelOrder(OrderStatus::PendingConfirmation);
        panelOrder(OrderStatus::Confirmed);
        panelOrder(OrderStatus::Confirmed, ['type' => OrderType::Wholesale]);

        $this->getJson('/api/v1/admin/orders?type=retail&status[]=CONFIRMED')
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.status_counts', [
                'PENDING_RECEIPT_REVIEW' => 0,
                'RECEIPT_REJECTED' => 0,
                'PENDING_CONFIRMATION' => 2,
                'CONFIRMED' => 1,
                'PREPARING' => 0,
                'OUT_FOR_DELIVERY' => 0,
                'DELIVERED' => 0,
                'CANCELLED' => 0,
            ]);
    });

    it('gives each row its actions for the viewer, as the detail does', function (string $viewer, array $actions) {
        panelAs($viewer);
        $order = panelOrder(OrderStatus::Preparing);
        OrderStatusHistory::factory()->create(['order_id' => $order->id, 'from_status' => OrderStatus::Confirmed, 'to_status' => OrderStatus::Preparing]);

        $row = $this->getJson(route('admin.orders.index'))->json('data.0');
        $detail = $this->getJson(route('admin.orders.show', $order))->json('data');

        expect($row['available_actions'])->toBe($actions)->toBe($detail['available_actions'])
            ->and($row['advance_to'])->toBe(['OUT_FOR_DELIVERY', 'DELIVERED'])->toBe($detail['advance_to']);
    })->with([
        'owner' => ['owner', ['advance', 'revert', 'cancel', 'block_customer']],
        'staff' => ['staff', ['advance', 'cancel']],
    ]);

    it('loads the rows actions without a query per row', function () {
        panelAs('owner');
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson(route('admin.orders.index'))->assertOk();

            return count(DB::getQueryLog());
        };
        panelOrder(OrderStatus::Delivered);
        $count(); // The token is checked on the first request only.
        $one = $count();

        foreach ([OrderStatus::Preparing, OrderStatus::OutForDelivery, OrderStatus::Delivered] as $status) {
            $order = Order::factory()->create(['status' => $status]);
            OrderStatusHistory::factory()->create(['order_id' => $order->id, 'from_status' => OrderStatus::Confirmed, 'to_status' => $status]);
        }

        expect($count())->toBe($one);
    });

    it('lists the newest first', function () {
        panelAs('staff');
        $old = panelOrder(attributes: ['submitted_at' => now()->subDay()]);
        $new = panelOrder();

        $this->getJson(route('admin.orders.index'))
            ->assertJsonPath('data.0.id', $new->id)
            ->assertJsonPath('data.1.id', $old->id);
    });
});

describe('detail', function () {
    it('gives the actions of each status', function (OrderStatus $status, array $actions, array $advanceTo) {
        panelAs('owner');
        $order = panelOrder($status);

        $this->getJson(route('admin.orders.show', $order))
            ->assertOk()
            ->assertJsonPath('data.available_actions', $actions)
            ->assertJsonPath('data.advance_to', $advanceTo);
    })->with([
        'receipt review' => [OrderStatus::PendingReceiptReview, ['confirm', 'reject_receipt', 'cancel', 'block_customer'], []],
        'receipt rejected' => [OrderStatus::ReceiptRejected, ['cancel', 'block_customer'], []],
        'awaiting confirmation' => [OrderStatus::PendingConfirmation, ['confirm', 'cancel', 'block_customer'], []],
        'confirmed' => [OrderStatus::Confirmed, ['advance', 'cancel', 'block_customer'], ['PREPARING', 'OUT_FOR_DELIVERY', 'DELIVERED']],
        'preparing' => [OrderStatus::Preparing, ['advance', 'cancel', 'block_customer'], ['OUT_FOR_DELIVERY', 'DELIVERED']],
        'out for delivery' => [OrderStatus::OutForDelivery, ['advance', 'cancel', 'block_customer'], ['DELIVERED']],
        'delivered' => [OrderStatus::Delivered, ['block_customer'], []],
        'cancelled' => [OrderStatus::Cancelled, ['block_customer'], []],
    ]);

    it('hides block_customer from staff without customers.block and for a blocked customer', function () {
        panelAs('staff');
        $order = panelOrder();

        $this->getJson(route('admin.orders.show', $order))->assertJsonPath('data.available_actions', ['confirm', 'cancel']);

        panelAs('owner');
        $this->customer->update(['status' => UserStatus::Blocked]);
        $this->getJson(route('admin.orders.show', $order))->assertJsonPath('data.available_actions', ['confirm', 'cancel']);
    });

    it('shows the panel fields and a timeline with the staff names', function () {
        $staff = panelAs('staff');
        $order = panelOrder(attributes: ['lat' => '33.5138000', 'lng' => '36.2765000']);
        $this->postJson(route('admin.orders.confirm', $order))->assertOk();

        $this->getJson(route('admin.orders.show', $order))
            ->assertOk()
            ->assertJsonPath('data.id', $order->id)
            ->assertJsonPath('data.number', $order->number)
            ->assertJsonPath('data.user_id', $this->customer->id)
            ->assertJsonPath('data.is_fraud', false)
            ->assertJsonPath('data.phone_matches_blocked', false)
            ->assertJsonPath('data.map_url', 'https://www.google.com/maps?q=33.5138,36.2765')
            ->assertJsonPath('data.admin_timeline.0.actor_type', 'admin')
            ->assertJsonPath('data.admin_timeline.0.actor', ['id' => $staff->id, 'name' => 'سارة الموظفة'])
            ->assertJsonPath('data.notes', []);
    });

    it('flags a phone used by a blocked account', function () {
        panelAs('staff');
        User::factory()->customer()->create(['phone' => '+963933000111', 'status' => UserStatus::Blocked]);

        $this->getJson(route('admin.orders.show', panelOrder(attributes: ['customer_phone' => '+963933000111'])))
            ->assertJsonPath('data.phone_matches_blocked', true);
    });
});

describe('actions', function () {
    it('confirms, rejects a receipt and advances', function () {
        panelAs('staff');
        $cod = panelOrder();
        $shamcash = panelOrder(OrderStatus::PendingReceiptReview, ['payment_method' => PaymentMethod::Shamcash]);
        PaymentReceipt::factory()->for($shamcash)->create();

        $this->postJson(route('admin.orders.confirm', $cod))->assertOk()->assertJsonPath('data.status', 'CONFIRMED');
        $this->postJson(route('admin.orders.advance', $cod), ['to' => 'OUT_FOR_DELIVERY', 'confirm' => true])->assertOk()->assertJsonPath('data.status', 'OUT_FOR_DELIVERY');
        $this->postJson(route('admin.orders.reject-receipt', $shamcash), ['reason' => 'غير واضح'])
            ->assertOk()
            ->assertJsonPath('data.status', 'RECEIPT_REJECTED')
            ->assertJsonPath('data.receipts.0.reject_reason', 'غير واضح');
    });

    it('refuses to go back or to an unknown step', function () {
        panelAs('staff');
        $order = panelOrder(OrderStatus::OutForDelivery);

        $this->postJson(route('admin.orders.advance', $order), ['to' => 'PREPARING'])->assertStatus(409)->assertJsonPath('code', 'STATE_CONFLICT');
        $this->postJson(route('admin.orders.advance', $order), ['to' => 'CONFIRMED'])->assertUnprocessable();
        $this->postJson(route('admin.orders.confirm', $order))->assertStatus(409)->assertJsonPath('details.current_status', 'OUT_FOR_DELIVERY');
    });

    it('forbids staff without customers.block to cancel with block, and cancels nothing', function () {
        panelAs('staff');
        $order = panelOrder();

        $this->postJson(route('admin.orders.cancel', $order), ['reason' => 'احتيال', 'block' => true])
            ->assertForbidden()
            ->assertJsonPath('code', 'FORBIDDEN');

        expect($order->fresh()->status)->toBe(OrderStatus::PendingConfirmation)
            ->and($this->customer->fresh()->isBlocked())->toBeFalse();
    });

    it('cancels as fraud and blocks the customer, whose tokens stop working', function () {
        $owner = panelAs('owner');
        $customerToken = $this->customer->createToken('store', ['store'])->plainTextToken;
        $order = panelOrder(OrderStatus::Confirmed, ['customer_phone' => '+963944123456']);

        $this->postJson(route('admin.orders.cancel', $order), ['reason' => 'طلب وهمي', 'fraud' => true, 'block' => true])
            ->assertOk()
            ->assertJsonPath('data.status', 'CANCELLED')
            ->assertJsonPath('data.cancelled_by', 'admin')
            ->assertJsonPath('data.is_fraud', true)
            ->assertJsonPath('data.phone_matches_blocked', true)
            ->assertJsonPath('data.available_actions', ['unmark_fraud']);

        expect($this->customer->fresh())
            ->status->toBe(UserStatus::Blocked)
            ->blocked_reason->toBe('طلب وهمي')
            ->blocked_by->toBe($owner->id)
            ->and($this->customer->tokens()->count())->toBe(0);

        $this->app['auth']->forgetGuards();
        $this->withToken($customerToken)->getJson('/api/v1/me')->assertUnauthorized();
    });

    it('lets the owner take off a fraud mark set by mistake, keeping the block', function () {
        panelAs('owner');
        $order = panelOrder(OrderStatus::Cancelled, ['is_fraud' => true]);
        $this->customer->update(['status' => UserStatus::Blocked]);

        $this->postJson(route('admin.orders.unmark-fraud', $order))
            ->assertOk()
            ->assertJsonPath('data.is_fraud', false)
            ->assertJsonPath('data.status', 'CANCELLED')
            ->assertJsonPath('data.available_actions', []);

        expect($this->customer->fresh()->status)->toBe(UserStatus::Blocked)
            ->and(AuditLog::query()->where('action', 'order.fraud_removed')->sole())
            ->before->toBe(['is_fraud' => true])
            ->after->toBe(['is_fraud' => false]);

        $this->postJson(route('admin.orders.unmark-fraud', $order))
            ->assertConflict()
            ->assertJsonPath('code', 'STATE_CONFLICT');
    });

    it('does not let staff take off a fraud mark', function () {
        panelAs('staff');
        $order = panelOrder(OrderStatus::Cancelled, ['is_fraud' => true]);

        expect($this->getJson(route('admin.orders.show', $order))->json('data.available_actions'))->not->toContain('unmark_fraud');
        $this->postJson(route('admin.orders.unmark-fraud', $order))->assertForbidden();
        expect($order->fresh()->is_fraud)->toBeTrue();
    });

    it('cancels without blocking', function () {
        panelAs('staff');

        $this->postJson(route('admin.orders.cancel', panelOrder()), ['reason' => 'نفد'])
            ->assertOk()
            ->assertJsonPath('data.status', 'CANCELLED')
            ->assertJsonPath('data.is_fraud', false);

        expect($this->customer->fresh()->isBlocked())->toBeFalse();
    });
});

describe('notes', function () {
    it('adds internal notes, oldest first, that the customer never sees', function () {
        $staff = panelAs('staff');
        $order = panelOrder();

        $this->postJson(route('admin.orders.notes.store', $order), ['body' => 'اتصلت بالزبون'])
            ->assertCreated()
            ->assertJsonPath('data.body', 'اتصلت بالزبون')
            ->assertJsonPath('data.author', ['id' => $staff->id, 'name' => 'سارة الموظفة']);
        $this->postJson(route('admin.orders.notes.store', $order), ['body' => 'لم يرد'])->assertCreated();
        $this->postJson(route('admin.orders.notes.store', $order), ['body' => ''])->assertUnprocessable();

        $this->getJson(route('admin.orders.show', $order))
            ->assertJsonPath('data.notes.0.body', 'اتصلت بالزبون')
            ->assertJsonPath('data.notes.1.body', 'لم يرد');

        $this->app['auth']->forgetGuards();
        $content = $this->withToken($this->customer->createToken('store', ['store'])->plainTextToken)
            ->getJson("/api/v1/orders/{$order->number}")
            ->assertOk()
            ->getContent();

        expect($content)->not->toContain('اتصلت بالزبون')->not->toContain('لم يرد');
    });
});

it('gives a signed link to the order\'s receipt only', function () {
    Storage::fake('local');
    panelAs('staff');
    $order = panelOrder(OrderStatus::PendingReceiptReview, ['payment_method' => PaymentMethod::Shamcash]);
    $receipt = PaymentReceipt::factory()->for($order)->create(['path' => 'receipts/x.jpg']);
    Storage::disk('local')->put('receipts/x.jpg', 'image');
    $other = PaymentReceipt::factory()->create();

    $url = $this->getJson(route('admin.orders.receipts.show', [$order, $receipt->id]))->assertOk()->json('data.url');
    $this->getJson(route('admin.orders.receipts.show', [$order, $other->id]))->assertNotFound();

    $this->app['auth']->forgetGuards();
    $this->withHeaders(['Authorization' => ''])->get($url)->assertOk();
});

it('refuses store tokens', function () {
    $this->withToken($this->customer->createToken('store', ['store'])->plainTextToken)
        ->getJson(route('admin.orders.index'))
        ->assertForbidden();
});
