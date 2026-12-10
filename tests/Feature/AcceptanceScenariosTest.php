<?php

use App\Enums\CouponUsageStatus;
use App\Enums\EmailEvent;
use App\Enums\OrderStatus;
use App\Mail\TransactionalEmail;
use App\Models\Coupon;
use App\Models\CouponUsage;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\SettingsService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Smartlife\Locations\Models\District;
use Smartlife\Locations\Models\Governorate;

/*
| T30: the six end-to-end acceptance scenarios, driven through the HTTP API only (apart from
| the fixtures), as the store and the panel would call it.
*/

beforeEach(function () {
    Mail::fake();
    Storage::fake('local');
    $settings = app(SettingsService::class);
    $settings->set(SettingsService::PAYMENT_METHODS, ['cod' => true, 'shamcash' => true]);
    $settings->set(SettingsService::SHAMCASH, [
        'account_number' => '5550001112',
        'account_name' => 'Smart Life LLC',
        'qr_path' => null,
        'instructions_ar' => 'حوّل المبلغ ثم ارفع الإيصال',
        'instructions_en' => 'Transfer, then upload the receipt',
    ]);

    $this->governorate = Governorate::factory()->create();
    $this->district = District::factory()->create(['governorate_id' => $this->governorate->id]);
    $this->product = Product::factory()->published()->create(['slug' => 'galaxy']);
    $this->variant = $this->product->variants()->sole();
    $this->owner = User::factory()->owner()->create()->createToken('admin', ['admin'])->plainTextToken;
});

/**
 * Switches the client to the given bearer token, or to a guest when null.
 */
function actingWith(?string $token): void
{
    app('auth')->forgetGuards();
    test()->flushHeaders()->withHeader('Accept-Language', '');

    if ($token !== null) {
        test()->withToken($token);
    }
}

function quoteHash(?string $coupon = null, string $method = 'cod'): string
{
    return test()->postJson('/api/v1/checkout/quote', array_filter([
        'governorate_id' => test()->governorate->id,
        'payment_method' => $method,
        'coupon_code' => $coupon,
    ]))->assertOk()->json('data.quote_hash');
}

/**
 * @param  array<string, mixed>  $input
 */
function submitOrder(string $quoteHash, array $input = []): TestResponse
{
    return test()->post('/api/v1/orders', [
        'idempotency_key' => (string) Str::uuid(),
        'payment_method' => 'cod',
        'customer_name' => 'سامر',
        'customer_phone' => '0944 123 456',
        'governorate_id' => test()->governorate->id,
        'district_id' => test()->district->id,
        'address_line' => 'شارع الجلاء، بناء 4',
        'lat' => 33.5138,
        'lng' => 36.2765,
        'quote_hash' => $quoteHash,
        ...$input,
    ], ['Accept' => 'application/json']);
}

function orderId(string $number): int
{
    return Order::query()->where('number', $number)->value('id');
}

function customerToken(): string
{
    return User::factory()->customer()->create()->createToken('store', ['store'])->plainTextToken;
}

it('1: a guest browses, registers, merges the cart, orders with a coupon and the order is delivered', function () {
    Coupon::factory()->create(['code' => 'SAVE10', 'pct' => '10.00']);
    $lines = [['variant_id' => $this->variant->id, 'qty' => 2]];

    actingWith(null);
    $this->getJson('/api/v1/products/galaxy')->assertOk()->assertJsonPath('data.variants.0.price', '100.00');
    $this->postJson('/api/v1/cart/preview', ['items' => $lines])->assertOk()->assertJsonPath('data.subtotal', '200.00');

    $token = $this->postJson('/api/v1/auth/register', [
        'type' => 'customer', 'name' => 'أحمد', 'email' => 'ahmad@example.com', 'password' => 'secret-pass',
    ])->assertCreated()->json('data.token');

    actingWith($token);
    $this->postJson('/api/v1/cart/merge', ['items' => $lines])->assertOk();
    $this->postJson('/api/v1/checkout/quote', ['governorate_id' => $this->governorate->id, 'payment_method' => 'cod', 'coupon_code' => 'SAVE10'])
        ->assertOk()
        ->assertJsonPath('data.coupon.code', 'SAVE10')
        ->assertJsonPath('data.total', '180.00');

    $number = submitOrder(quoteHash('SAVE10'), ['coupon_code' => 'SAVE10'])
        ->assertCreated()
        ->assertJsonPath('data.status', 'PENDING_CONFIRMATION')
        ->assertJsonPath('data.total', '180.00')
        ->json('data.number');
    $this->getJson('/api/v1/cart')->assertOk()->assertJsonCount(0, 'data.lines');

    actingWith($this->owner);
    $id = orderId($number);
    $this->postJson("/api/v1/admin/orders/{$id}/confirm")->assertOk()->assertJsonPath('data.status', 'CONFIRMED');
    foreach (['PREPARING', 'OUT_FOR_DELIVERY', 'DELIVERED'] as $status) {
        $this->postJson("/api/v1/admin/orders/{$id}/advance", ['to' => $status])->assertOk()->assertJsonPath('data.status', $status);
    }

    actingWith($token);
    $this->getJson("/api/v1/orders/{$number}")->assertOk()->assertJsonPath('data.status', 'DELIVERED');

    $emails = Mail::queued(TransactionalEmail::class);
    expect($emails->map(fn (TransactionalEmail $mail) => $mail->event)->all())->toBe([
        EmailEvent::OrderPlaced, EmailEvent::OrderConfirmed, EmailEvent::OrderPreparing,
        EmailEvent::OrderOutForDelivery, EmailEvent::OrderDelivered,
    ])->and($emails->every(fn (TransactionalEmail $mail) => $mail->hasTo('ahmad@example.com')))->toBeTrue();
});

it('2: a ShamCash receipt is rejected, replaced, accepted, then the panel cancels with a refund notice and the coupon returns', function () {
    $coupon = Coupon::factory()->create(['code' => 'SAVE10']);
    $customer = customerToken();

    actingWith($customer);
    $this->postJson('/api/v1/cart/items', ['variant_id' => $this->variant->id, 'qty' => 1])->assertSuccessful();
    $number = submitOrder(quoteHash('SAVE10', 'shamcash'), [
        'payment_method' => 'shamcash', 'coupon_code' => 'SAVE10', 'receipt' => UploadedFile::fake()->image('receipt.jpg', 400, 600),
    ])->assertCreated()->assertJsonPath('data.status', 'PENDING_RECEIPT_REVIEW')->json('data.number');
    expect($coupon->fresh()->uses_count)->toBe(1);

    actingWith($this->owner);
    $id = orderId($number);
    $this->postJson("/api/v1/admin/orders/{$id}/reject-receipt", ['reason' => 'الإيصال غير واضح'])
        ->assertOk()->assertJsonPath('data.status', 'RECEIPT_REJECTED');

    actingWith($customer);
    $this->post("/api/v1/orders/{$number}/receipts", ['receipt' => UploadedFile::fake()->image('again.jpg', 400, 600)], ['Accept' => 'application/json'])
        ->assertSuccessful()
        ->assertJsonPath('data.status', 'PENDING_RECEIPT_REVIEW')
        ->assertJsonCount(2, 'data.receipts');

    actingWith($this->owner);
    $this->postJson("/api/v1/admin/orders/{$id}/confirm")->assertOk()->assertJsonPath('data.status', 'CONFIRMED');
    $this->postJson("/api/v1/admin/orders/{$id}/cancel", ['reason' => 'نفد المخزون'])->assertOk()->assertJsonPath('data.status', 'CANCELLED');

    actingWith($customer);
    $this->getJson("/api/v1/orders/{$number}")
        ->assertOk()
        ->assertJsonPath('data.status', 'CANCELLED')
        ->assertJsonPath('data.refund_notice', true);

    expect($coupon->fresh()->uses_count)->toBe(0)
        ->and(CouponUsage::query()->sole()->status)->toBe(CouponUsageStatus::Returned);
});

it('3: a trader signs up, is refused at checkout while pending, orders wholesale once approved and sees retail when suspended', function () {
    actingWith(null);
    $response = $this->post('/api/v1/auth/register', [
        'type' => 'trader', 'name' => 'تاجر', 'email' => 'shop@example.com', 'password' => 'secret-pass',
        'phone' => '+963944123456', 'shop_name' => 'محل الحياة', 'governorate_id' => $this->governorate->id,
        'district_id' => $this->district->id, 'address' => 'شارع بغداد', 'cr_image' => UploadedFile::fake()->image('cr.jpg'),
    ], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.user.trader_status', 'pending');
    $token = $response->json('data.token');
    $traderId = $response->json('data.user.id');

    actingWith($token);
    $this->postJson('/api/v1/cart/items', ['variant_id' => $this->variant->id, 'qty' => 2])->assertSuccessful();
    $this->postJson('/api/v1/checkout/quote', ['governorate_id' => $this->governorate->id, 'payment_method' => 'cod'])
        ->assertForbidden()->assertJsonPath('code', 'TRADER_PENDING');

    actingWith($this->owner);
    $this->postJson("/api/v1/admin/traders/{$traderId}/approve")->assertOk();

    actingWith($token);
    $this->getJson('/api/v1/products/galaxy')
        ->assertOk()
        ->assertJsonPath('data.variants.0.price', '90.00')
        ->assertJsonPath('data.variants.0.price_type', 'wholesale');
    submitOrder(quoteHash())
        ->assertCreated()
        ->assertJsonPath('data.type', 'wholesale')
        ->assertJsonPath('data.total', '180.00');

    actingWith($this->owner);
    $this->postJson("/api/v1/admin/traders/{$traderId}/suspend", ['reason' => 'تأخر بالدفع'])->assertOk();

    actingWith($token);
    $this->getJson('/api/v1/products/galaxy')
        ->assertOk()
        ->assertJsonPath('data.variants.0.price', '100.00')
        ->assertJsonPath('data.variants.0.price_type', 'retail');
});

it('4: a price change between the quote and the order asks for a new quote, and a repeated key returns the same order', function () {
    $customer = customerToken();
    actingWith($customer);
    $this->postJson('/api/v1/cart/items', ['variant_id' => $this->variant->id, 'qty' => 1])->assertSuccessful();
    $staleHash = quoteHash();

    actingWith($this->owner);
    $this->putJson("/api/v1/admin/products/{$this->product->id}/variants", ['variants' => [
        ['id' => $this->variant->id, 'retail_price' => '120.00'],
    ]])->assertOk();

    actingWith($customer);
    submitOrder($staleHash)->assertConflict()->assertJsonPath('code', 'PRICE_CHANGED');

    $key = (string) Str::uuid();
    $first = submitOrder(quoteHash(), ['idempotency_key' => $key])->assertCreated()->assertJsonPath('data.total', '120.00');
    submitOrder('anything', ['idempotency_key' => $key])->assertOk()->assertJsonPath('data.number', $first->json('data.number'));

    expect(Order::query()->count())->toBe(1);
});

it('5: blocking a customer revokes their tokens and keeps their open order, which the panel completes', function () {
    $user = User::factory()->customer()->create();
    $token = $user->createToken('store', ['store'])->plainTextToken;
    actingWith($token);
    $this->postJson('/api/v1/cart/items', ['variant_id' => $this->variant->id, 'qty' => 1])->assertSuccessful();
    $number = submitOrder(quoteHash())->assertCreated()->json('data.number');

    actingWith($this->owner);
    $this->postJson("/api/v1/admin/customers/{$user->id}/block", ['reason' => 'احتيال'])->assertOk();
    expect($user->tokens()->count())->toBe(0);

    actingWith($token);
    $this->getJson('/api/v1/me')->assertUnauthorized();

    actingWith($this->owner);
    $id = orderId($number);
    $this->getJson("/api/v1/admin/orders/{$id}")->assertOk()->assertJsonPath('data.status', 'PENDING_CONFIRMATION');
    $this->postJson("/api/v1/admin/orders/{$id}/confirm")->assertOk();
    $this->postJson("/api/v1/admin/orders/{$id}/advance", ['to' => 'DELIVERED', 'confirm' => true])->assertOk()->assertJsonPath('data.status', 'DELIVERED');

    expect(Order::query()->sole()->status)->toBe(OrderStatus::Delivered);
});

it('6: staff run orders and products but are refused prices, coupons, settings and the audit log', function () {
    actingWith(customerToken());
    $this->postJson('/api/v1/cart/items', ['variant_id' => $this->variant->id, 'qty' => 1])->assertSuccessful();
    $id = orderId(submitOrder(quoteHash())->assertCreated()->json('data.number'));

    actingWith(User::factory()->staff()->create()->createToken('admin', ['admin'])->plainTextToken);
    $this->getJson('/api/v1/admin/orders')->assertOk()->assertJsonPath('meta.total', 1);
    $this->postJson("/api/v1/admin/orders/{$id}/confirm")->assertOk()->assertJsonPath('data.status', 'CONFIRMED');
    $this->getJson('/api/v1/admin/products')->assertOk();
    $this->patchJson("/api/v1/admin/products/{$this->product->id}", ['name_ar' => 'جالكسي'])->assertOk();
    $this->patchJson("/api/v1/admin/variants/{$this->variant->id}/availability", ['is_available' => false])->assertOk();

    $this->putJson("/api/v1/admin/products/{$this->product->id}/variants", ['variants' => [
        ['id' => $this->variant->id, 'retail_price' => '150.00'],
    ]])->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
    $this->getJson('/api/v1/admin/coupons')->assertForbidden();
    $this->postJson('/api/v1/admin/coupons', ['code' => 'X'])->assertForbidden();
    $this->getJson('/api/v1/admin/settings/store')->assertForbidden();
    $this->getJson('/api/v1/admin/settings/payments')->assertForbidden();
    $this->getJson('/api/v1/admin/audit-logs')->assertForbidden();

    expect($this->variant->fresh()->retail_price)->toBe('100.00');
});
