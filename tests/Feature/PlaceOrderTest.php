<?php

use App\Enums\CouponUsageStatus;
use App\Enums\TraderSource;
use App\Enums\TraderStatus;
use App\Events\OrderPlaced;
use App\Models\Address;
use App\Models\Cart;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Models\Variant;
use App\Services\ExchangeRateService;
use App\Services\SettingsService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Smartlife\Locations\Models\District;
use Smartlife\Locations\Models\Governorate;

beforeEach(function () {
    $this->withHeader('Accept-Language', '');
    Storage::fake('local');
    app(SettingsService::class)->set(SettingsService::PAYMENT_METHODS, ['cod' => true, 'shamcash' => true]);
    $this->governorate = Governorate::factory()->create(['name_ar' => 'دمشق']);
    $this->district = District::factory()->create(['governorate_id' => $this->governorate->id, 'name_ar' => 'المزة']);
    $this->user = User::factory()->customer()->create();
});

/**
 * A sellable variant (retail 100.00, wholesale 80.00 unless given).
 *
 * @param  array<string, mixed>  $attributes
 */
function orderVariant(array $attributes = [], ?Product $product = null): Variant
{
    $product ??= Product::factory()->create(['is_visible' => true, 'is_publishable' => true]);

    return Variant::factory()->for($product)->create(['retail_price' => '100.00', 'wholesale_price' => '80.00', 'combination_key' => 'k'.fake()->unique()->numberBetween(), ...$attributes]);
}

/**
 * @param  array<int, int>  $lines  qty per variant id
 */
function cartOf(User $user, array $lines): void
{
    $cart = Cart::firstOrCreate(['user_id' => $user->id]);

    foreach ($lines as $variantId => $qty) {
        $cart->items()->create(['variant_id' => $variantId, 'qty' => $qty]);
    }
}

/**
 * Quotes the user's cart like the summary page, then places the order with that quote_hash.
 *
 * @param  array<string, mixed>  $input
 */
function placeOrder(User $user, array $input = []): TestResponse
{
    app('auth')->forgetGuards();
    test()->withToken($user->createToken('store', ['store'])->plainTextToken);
    $method = $input['payment_method'] ?? 'cod';

    $hash = $input['quote_hash'] ?? test()->postJson('/api/v1/checkout/quote', array_filter([
        'governorate_id' => $input['governorate_id'] ?? test()->governorate->id,
        'payment_method' => $method,
        'coupon_code' => $input['coupon_code'] ?? null,
    ]))->assertOk()->json('data.quote_hash');

    return test()->post('/api/v1/orders', [
        'idempotency_key' => (string) Str::uuid(),
        'payment_method' => $method,
        'customer_name' => 'سامر',
        'customer_phone' => '0944 123 456',
        'governorate_id' => test()->governorate->id,
        'district_id' => test()->district->id,
        'address_line' => 'شارع الجلاء، بناء 4',
        'lat' => 33.5138,
        'lng' => 36.2765,
        ...$input,
        'quote_hash' => $hash,
    ], ['Accept' => 'application/json']);
}

it('places a cash on delivery order with a fixed copy of the address and empties the cart', function () {
    Event::fake([OrderPlaced::class]);
    $variant = orderVariant();
    cartOf($this->user, [$variant->id => 2]);

    $response = placeOrder($this->user, ['preferred_place' => 'قرب الجامع', 'notes' => 'بعد العصر'])
        ->assertCreated()
        ->assertJsonPath('data.status', 'PENDING_CONFIRMATION')
        ->assertJsonPath('data.type', 'retail')
        ->assertJsonPath('data.total', '200.00')
        ->assertJsonPath('data.customer.phone', '+963944123456')
        ->assertJsonPath('data.customer.email', $this->user->email)
        ->assertJsonPath('data.delivery.governorate_name', 'دمشق')
        ->assertJsonPath('data.delivery.district_name', 'المزة')
        ->assertJsonPath('data.delivery.preferred_place', 'قرب الجامع')
        ->assertJsonPath('data.items.0.qty', 2)
        ->assertJsonPath('data.items.0.unit_price', '100.00')
        ->assertJsonPath('data.timeline.0', ['from_status' => null, 'to_status' => 'PENDING_CONFIRMATION', 'reason' => null, 'at' => Order::first()->statusHistory()->first()->created_at->toIso8601ZuluString()])
        ->assertJsonPath('data.can_cancel', true)
        ->assertJsonPath('data.can_upload_receipt', false);

    $order = Order::sole();
    expect($response->json('data.number'))->toBe('SL-'.(10000 + $order->id))
        ->and($this->user->cart->items()->count())->toBe(0)
        ->and($order->district_id)->toBe($this->district->id)
        ->and($order->statusHistory()->first()->actor_type->value)->toBe('customer')
        ->and($response->getContent())->not->toContain('80.00');
    Event::assertDispatched(OrderPlaced::class, fn (OrderPlaced $event) => $event->order->is($order));
});

it('returns the same order for a repeated idempotency key without using the coupon again', function () {
    $coupon = Coupon::factory()->create(['code' => 'SAVE10']);
    cartOf($this->user, [orderVariant()->id => 1]);
    $key = (string) Str::uuid();

    $first = placeOrder($this->user, ['idempotency_key' => $key, 'coupon_code' => 'SAVE10'])->assertCreated();
    $again = placeOrder($this->user, ['idempotency_key' => $key, 'coupon_code' => 'SAVE10', 'quote_hash' => 'anything'])->assertOk();

    expect($again->json('data.number'))->toBe($first->json('data.number'))
        ->and(Order::count())->toBe(1)
        ->and($coupon->fresh()->uses_count)->toBe(1)
        ->and($first->json('data.coupon'))->toBe(['code' => 'SAVE10', 'type' => 'pct', 'pct' => '10.00', 'amount' => null, 'max_discount' => null])
        ->and($first->json('data.total'))->toBe('90.00');
});

it('lets another user use the same idempotency key', function () {
    $key = (string) Str::uuid();
    $other = User::factory()->customer()->create();
    cartOf($this->user, [orderVariant()->id => 1]);
    cartOf($other, [orderVariant()->id => 1]);

    placeOrder($this->user, ['idempotency_key' => $key])->assertCreated();
    placeOrder($other, ['idempotency_key' => $key])->assertCreated();

    expect(Order::where('idempotency_key', $key)->pluck('user_id')->all())->toEqualCanonicalizing([$this->user->id, $other->id]);
});

it('needs a receipt for ShamCash', function () {
    cartOf($this->user, [orderVariant()->id => 1]);

    placeOrder($this->user, ['payment_method' => 'shamcash'])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'RECEIPT_REQUIRED');

    expect(Order::count())->toBe(0);
});

it('stores the ShamCash receipt privately and waits for its review', function () {
    cartOf($this->user, [orderVariant()->id => 1]);

    placeOrder($this->user, ['payment_method' => 'shamcash', 'receipt' => UploadedFile::fake()->image('receipt.jpg', 400, 600)])
        ->assertCreated()
        ->assertJsonPath('data.status', 'PENDING_RECEIPT_REVIEW')
        ->assertJsonPath('data.receipts.0.status', 'pending')
        ->assertJsonPath('data.can_cancel', true);

    $receipt = Order::first()->receipts()->sole();
    expect($receipt->path)->toStartWith("receipts/{$this->user->id}/");
    Storage::disk('local')->assertExists($receipt->path);
});

it('refuses a receipt that is not an image', function () {
    cartOf($this->user, [orderVariant()->id => 1]);

    placeOrder($this->user, ['payment_method' => 'shamcash', 'receipt' => UploadedFile::fake()->create('receipt.pdf', 100, 'application/pdf')])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_FAILED')
        ->assertJsonValidationErrors('receipt', 'details');
});

it('refuses a price changed since the quote with the new quote', function () {
    $variant = orderVariant();
    cartOf($this->user, [$variant->id => 1]);
    $hash = test()->withToken($this->user->createToken('store', ['store'])->plainTextToken)
        ->postJson('/api/v1/checkout/quote', ['governorate_id' => $this->governorate->id, 'payment_method' => 'cod'])
        ->json('data.quote_hash');
    $variant->update(['retail_price' => '120.00']);

    $response = placeOrder($this->user, ['quote_hash' => $hash])
        ->assertStatus(409)
        ->assertJsonPath('code', 'PRICE_CHANGED')
        ->assertJsonPath('details.quote.total', '120.00');

    expect(Order::count())->toBe(0);
    placeOrder($this->user, ['quote_hash' => $response->json('details.quote.quote_hash')])->assertCreated()->assertJsonPath('data.total', '120.00');
});

it('keeps the order as it was when the product changes later', function () {
    $variant = orderVariant();
    $variant->product->update(['name_ar' => 'هاتف قديم']);
    cartOf($this->user, [$variant->id => 1]);
    $number = placeOrder($this->user)->assertCreated()->json('data.number');

    $variant->product->update(['name_ar' => 'هاتف جديد', 'slug' => 'new-slug']);
    $variant->update(['retail_price' => '500.00']);

    $item = Order::where('number', $number)->sole()->items()->sole();
    expect($item->product_name_ar)->toBe('هاتف قديم')
        ->and($item->product_slug)->not->toBe('new-slug')
        ->and($item->unit_price)->toBe('100.00')
        ->and($item->line_total)->toBe('100.00');
});

it('gives the last use of a coupon to the first of two orders', function () {
    $coupon = Coupon::factory()->create(['code' => 'LAST1', 'max_uses' => 1]);
    $other = User::factory()->customer()->create();
    cartOf($this->user, [orderVariant()->id => 1]);
    cartOf($other, [orderVariant()->id => 1]);
    app('auth')->forgetGuards();
    $otherHash = test()->withToken($other->createToken('store', ['store'])->plainTextToken)
        ->postJson('/api/v1/checkout/quote', ['governorate_id' => $this->governorate->id, 'payment_method' => 'cod', 'coupon_code' => 'LAST1'])
        ->json('data.quote_hash');

    placeOrder($this->user, ['coupon_code' => 'LAST1'])->assertCreated();
    placeOrder($other, ['coupon_code' => 'LAST1', 'quote_hash' => $otherHash])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'COUPON_INVALID')
        ->assertJsonPath('details.reason', 'exhausted');

    expect($coupon->fresh()->uses_count)->toBe(1)
        ->and($coupon->usages()->where('status', CouponUsageStatus::Active)->count())->toBe(1)
        ->and(Order::count())->toBe(1);
});

it('makes a wholesale order for an approved trader at the wholesale minimum', function () {
    $trader = User::factory()->trader()->create();
    $product = Product::factory()->create(['is_visible' => true, 'is_publishable' => true, 'wholesale_min_qty' => 5]);
    cartOf($trader, [orderVariant([], $product)->id => 5]);

    placeOrder($trader)
        ->assertCreated()
        ->assertJsonPath('data.type', 'wholesale')
        ->assertJsonPath('data.items.0.price_type', 'wholesale')
        ->assertJsonPath('data.total', '400.00');
});

it('rolls back, deletes the receipt and sends no event when the order fails', function () {
    Event::fake([OrderPlaced::class]);
    cartOf($this->user, [orderVariant()->id => 1]);
    Order::creating(fn () => throw new RuntimeException('boom'));

    $this->withoutExceptionHandling();
    expect(fn () => placeOrder($this->user, ['payment_method' => 'shamcash', 'receipt' => UploadedFile::fake()->image('receipt.png', 300, 300)]))
        ->toThrow(RuntimeException::class, 'boom');

    expect(Order::count())->toBe(0)
        ->and($this->user->cart->items()->count())->toBe(1)
        ->and(Storage::disk('local')->allFiles())->toBe([]);
    Event::assertNotDispatched(OrderPlaced::class);
});

it('delivers to a saved address of the user and refuses another user\'s', function () {
    cartOf($this->user, [orderVariant()->id => 1]);
    $mine = Address::factory()->for($this->user)->create(['governorate_id' => $this->governorate->id, 'address_line' => 'عنواني المحفوظ', 'district_other' => 'حي خاص']);
    $theirs = Address::factory()->create(['governorate_id' => $this->governorate->id]);

    placeOrder($this->user, ['address_id' => $theirs->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('address_id', 'details');

    placeOrder($this->user, ['address_id' => $mine->id, 'address_line' => null, 'governorate_id' => null, 'district_id' => null])
        ->assertCreated()
        ->assertJsonPath('data.delivery.address_line', 'عنواني المحفوظ')
        ->assertJsonPath('data.delivery.district_name', 'حي خاص')
        ->assertJsonPath('data.delivery.district_other', true);
});

it('saves the new address when asked', function () {
    cartOf($this->user, [orderVariant()->id => 1]);

    placeOrder($this->user, ['save_address' => true, 'address_label' => 'العمل'])->assertCreated();

    expect($this->user->addresses()->sole())
        ->label->toBe('العمل')
        ->address_line->toBe('شارع الجلاء، بناء 4')
        ->district_id->toBe($this->district->id)
        ->is_default->toBeTrue();
});

it('refuses coordinates outside Syria', function () {
    cartOf($this->user, [orderVariant()->id => 1]);

    placeOrder($this->user, ['lat' => 48.85, 'lng' => 2.35])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['lat', 'lng'], 'details');
});

it('requires the map point of a new address, named in Arabic', function () {
    cartOf($this->user, [orderVariant()->id => 1]);

    $response = placeOrder($this->user, ['lat' => null, 'lng' => null])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['lat', 'lng'], 'details');

    expect($response->json('details.lat.0'))->toContain('خط العرض');
});

it('refuses a trader still pending review', function () {
    $pending = User::factory()->trader(TraderStatus::Pending)->create();
    $pending->traderProfile->update(['source' => TraderSource::Signup]);
    cartOf($pending, [orderVariant()->id => 1]);

    placeOrder($pending, ['quote_hash' => str_repeat('a', 64)])
        ->assertForbidden()
        ->assertJsonPath('code', 'TRADER_PENDING');
});

it('limits orders to 10 a minute per user', function () {
    foreach (range(1, 10) as $i) {
        placeOrder($this->user, ['quote_hash' => str_repeat('a', 64)])->assertUnprocessable();
    }

    placeOrder($this->user, ['quote_hash' => str_repeat('a', 64)])->assertStatus(429);
});

it('needs a store token', function () {
    $this->postJson('/api/v1/orders', [])->assertUnauthorized();
});

describe('delivery fee (REQ13)', function () {
    it('adds the governorate fee to the total, after the coupon, in dollars and pounds', function () {
        app(ExchangeRateService::class)->update(['mode' => 'manual', 'manual_rate' => '155.00']);
        $this->governorate->update(['delivery_fee' => '3.33', 'delivery_days_min' => 1, 'delivery_days_max' => 2]);
        Coupon::factory()->create(['code' => 'SAVE10']);
        cartOf($this->user, [orderVariant()->id => 1]);
        $this->withToken($this->user->createToken('store', ['store'])->plainTextToken);

        // 90.00 × 155 = 13950 and 3.33 × 155 = 516.15 → 520.
        $this->postJson('/api/v1/checkout/quote', ['governorate_id' => $this->governorate->id, 'payment_method' => 'cod', 'coupon_code' => 'SAVE10'])
            ->assertOk()
            ->assertJsonPath('data.discount_total', '10.00')->assertJsonPath('data.delivery_fee', '3.33')->assertJsonPath('data.total', '93.33')
            ->assertJsonPath('data.delivery_days_min', 1)->assertJsonPath('data.delivery_days_max', 2)
            ->assertJsonPath('data.delivery_fee_syp', '520')->assertJsonPath('data.total_syp', '14470');

        placeOrder($this->user, ['coupon_code' => 'SAVE10'])
            ->assertCreated()
            ->assertJsonPath('data.delivery_fee', '3.33')->assertJsonPath('data.total', '93.33')->assertJsonPath('data.total_syp', '14470');

        // A later fee does not change the order, and sales count the goods only.
        $this->governorate->update(['delivery_fee' => '50.00']);
        $order = Order::query()->sole();
        expect($order->delivery_fee)->toBe('3.33')->and($order->goodsTotal())->toBe('90.00');

        $order->update(['status' => 'DELIVERED']);
        app('auth')->forgetGuards();
        $this->withToken(User::factory()->owner()->create()->createToken('admin', ['admin'])->plainTextToken);
        $this->getJson('/api/v1/admin/dashboard')
            ->assertJsonPath('data.sales.total', '90.00')->assertJsonPath('data.sales.total_syp', '13950')
            ->assertJsonPath('data.sales.average_order_value', '90.00');
        $this->getJson('/api/v1/admin/customers')->assertJsonPath('data.0.confirmed_total', '90.00');
        $this->getJson('/api/v1/admin/orders')->assertJsonPath('data.0.total', '93.33')->assertJsonPath('data.0.total_syp', '14470');
    });

    it('asks to confirm again when the fee changed since the quote', function (?string $fee) {
        cartOf($this->user, [orderVariant()->id => 1]);
        $this->withToken($this->user->createToken('store', ['store'])->plainTextToken);
        $hash = $this->postJson('/api/v1/checkout/quote', ['governorate_id' => $this->governorate->id, 'payment_method' => 'cod'])
            ->assertJsonPath('data.delivery_fee', null)->assertJsonPath('data.total', '100.00')->json('data.quote_hash');
        $this->governorate->update(['delivery_fee' => $fee]);

        placeOrder($this->user, ['quote_hash' => $hash])
            ->assertStatus(409)->assertJsonPath('code', 'PRICE_CHANGED')->assertJsonPath('details.quote.delivery_fee', $fee);
    })->with(['a fee' => ['5.00'], 'free' => ['0.00']]);

    it('links a typed district it knows and keeps the text', function () {
        $this->district->update(['name_ar' => 'المزة']);
        cartOf($this->user, [orderVariant()->id => 1]);

        placeOrder($this->user, ['district_id' => null, 'district_other' => 'مزه'])->assertCreated();

        expect(Order::query()->sole())->district_id->toBe($this->district->id)->district_other->toBeFalse()->district_name->toBe('مزه');
    });
});
