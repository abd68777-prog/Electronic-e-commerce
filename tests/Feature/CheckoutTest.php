<?php

use App\Enums\TraderSource;
use App\Enums\TraderStatus;
use App\Enums\VariantStatus;
use App\Models\Cart;
use App\Models\Coupon;
use App\Models\Product;
use App\Models\TraderStatusHistory;
use App\Models\User;
use App\Models\Variant;
use App\Services\SettingsService;
use App\Services\Storefront\QuoteHasher;
use Illuminate\Testing\TestResponse;
use Smartlife\Locations\Models\Governorate;

beforeEach(function () {
    $this->withHeader('Accept-Language', '');
    $this->settings = app(SettingsService::class);
    $this->settings->set(SettingsService::PAYMENT_METHODS, ['cod' => true, 'shamcash' => true]);
    $this->settings->set(SettingsService::SHAMCASH, [
        'account_number' => '5550001112',
        'account_name' => 'Smart Life LLC',
        'qr_path' => 'uploads/shamcash_qr/qr.webp',
        'instructions_ar' => 'حوّل المبلغ ثم ارفع الإيصال',
        'instructions_en' => 'Transfer, then upload the receipt',
    ]);
    $this->governorate = Governorate::factory()->create();
    $this->user = User::factory()->customer()->create();
});

/**
 * A sellable variant (retail 100.00, wholesale 80.00 unless given).
 *
 * @param  array<string, mixed>  $attributes
 */
function checkoutVariant(array $attributes = [], ?Product $product = null): Variant
{
    $product ??= Product::factory()->create(['is_visible' => true, 'is_publishable' => true]);

    return Variant::factory()->for($product)->create(['retail_price' => '100.00', 'wholesale_price' => '80.00', 'combination_key' => 'k'.fake()->unique()->numberBetween(), ...$attributes]);
}

/**
 * Puts lines in the user's cart with the prices they would have seen.
 *
 * @param  array<int, int>  $lines  qty per variant id
 */
function fillCart(User $user, array $lines): void
{
    $cart = Cart::firstOrCreate(['user_id' => $user->id]);

    foreach ($lines as $variantId => $qty) {
        $cart->items()->create(['variant_id' => $variantId, 'qty' => $qty]);
    }

    test()->withToken($user->createToken('store', ['store'])->plainTextToken)->getJson('/api/v1/cart')->assertOk();
}

/**
 * @param  array<string, mixed>  $input
 */
function quote(array $input = []): TestResponse
{
    return test()->postJson('/api/v1/checkout/quote', ['governorate_id' => test()->governorate->id, 'payment_method' => 'cod', ...$input]);
}

describe('payment info', function () {
    beforeEach(function () {
        $this->withToken($this->user->createToken('store', ['store'])->plainTextToken);
    });

    it('shows the ShamCash account while ShamCash is enabled', function () {
        $this->withHeader('Accept-Language', 'en')->getJson('/api/v1/checkout/payment-info')
            ->assertOk()
            ->assertJsonPath('data.methods', ['cod', 'shamcash'])
            ->assertJsonPath('data.shamcash.account_number', '5550001112')
            ->assertJsonPath('data.shamcash.account_name', 'Smart Life LLC')
            ->assertJsonPath('data.shamcash.instructions', 'Transfer, then upload the receipt');
    });

    it('has no ShamCash account while ShamCash is disabled', function () {
        $this->settings->set(SettingsService::PAYMENT_METHODS, ['cod' => true, 'shamcash' => false]);

        $response = $this->getJson('/api/v1/checkout/payment-info')
            ->assertOk()
            ->assertJsonPath('data.methods', ['cod'])
            ->assertJsonPath('data.shamcash', null);

        expect($response->getContent())->not->toContain('5550001112');
    });

    it('needs a store token', function () {
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => ''])->getJson('/api/v1/checkout/payment-info')->assertUnauthorized();
    });
});

describe('quote', function () {
    it('prices the cart with a 10% coupon and a stable hash', function () {
        $first = checkoutVariant();
        $second = checkoutVariant(['retail_price' => '37.40']);
        Coupon::factory()->create(['code' => 'SAVE10', 'type' => 'pct', 'pct' => '10.00', 'amount' => null, 'max_discount' => null]);
        fillCart($this->user, [$first->id => 2, $second->id => 1]);

        $data = quote(['coupon_code' => 'save10', 'payment_method' => 'shamcash'])->assertOk()->json('data');

        expect($data)->toMatchArray([
            'subtotal' => '237.40',
            'coupon' => ['code' => 'SAVE10', 'type' => 'pct', 'pct' => '10.00', 'amount' => null, 'max_discount' => null],
            'discount_total' => '24.00',
            'total' => '213.40',
            'payment_method' => 'shamcash',
        ])
            ->and($data['lines'])->toHaveCount(2)
            ->and($data['quote_hash'])->toBe(QuoteHasher::hash([
                ['variant_id' => $first->id, 'qty' => 2, 'price_type' => 'retail', 'unit_price' => '100.00'],
                ['variant_id' => $second->id, 'qty' => 1, 'price_type' => 'retail', 'unit_price' => '37.40'],
            ], 'SAVE10', '24.00', '213.40', 'shamcash'))
            ->and(quote(['coupon_code' => 'SAVE10', 'payment_method' => 'shamcash'])->json('data.quote_hash'))->toBe($data['quote_hash']);
    });

    it('has no coupon and no discount without a code', function () {
        fillCart($this->user, [checkoutVariant()->id => 1]);

        quote()->assertOk()
            ->assertJsonPath('data.coupon', null)
            ->assertJsonPath('data.discount_total', '0.00')
            ->assertJsonPath('data.total', '100.00');
    });

    it('keeps the hash when the lines are reordered and changes it with a quantity', function () {
        $lines = [
            ['variant_id' => 7, 'qty' => 2, 'price_type' => 'retail', 'unit_price' => '10.00'],
            ['variant_id' => 3, 'qty' => 1, 'price_type' => 'retail', 'unit_price' => '5.00'],
        ];
        $hash = QuoteHasher::hash($lines, 'save10', '0.00', '25.00', 'cod');

        expect(QuoteHasher::hash(array_reverse($lines), 'SAVE10', '0.00', '25.00', 'cod'))->toBe($hash)
            ->and(QuoteHasher::hash([[...$lines[0], 'qty' => 3], $lines[1]], 'SAVE10', '0.00', '25.00', 'cod'))->not->toBe($hash)
            ->and($hash)->toMatch('/^[0-9a-f]{64}$/');
    });

    it('gives the same hash for the same cart in another order', function () {
        $first = checkoutVariant();
        $second = checkoutVariant();
        fillCart($this->user, [$first->id => 1, $second->id => 2]);
        $hash = quote()->json('data.quote_hash');

        $other = User::factory()->customer()->create();
        fillCart($other, [$second->id => 2, $first->id => 1]);

        expect(quote()->json('data.quote_hash'))->toBe($hash);
    });

    it('refuses a changed price once, then quotes the new one', function () {
        $variant = checkoutVariant();
        fillCart($this->user, [$variant->id => 1]);
        $variant->update(['retail_price' => '120.00']);

        quote()->assertStatus(409)
            ->assertJsonPath('code', 'PRICE_CHANGED')
            ->assertJsonPath('details.lines.0', ['variant_id' => $variant->id, 'previous_unit_price' => '100.00', 'unit_price' => '120.00']);

        quote()->assertOk()->assertJsonPath('data.total', '120.00');
    });

    it('prices an approved trader at wholesale once a product reaches its minimum over two colours', function () {
        $trader = User::factory()->trader()->create();
        $product = Product::factory()->create(['is_visible' => true, 'is_publishable' => true, 'wholesale_min_qty' => 10]);
        $black = checkoutVariant([], $product);
        $white = checkoutVariant([], $product);

        fillCart($trader, [$black->id => 4, $white->id => 4]);
        quote()->assertOk()->assertJsonPath('data.lines.0.price_type', 'retail')->assertJsonPath('data.total', '800.00');

        $trader->cart->items()->where('variant_id', $black->id)->update(['qty' => 6]);

        quote()->assertOk()
            ->assertJsonPath('data.lines.0.price_type', 'wholesale')
            ->assertJsonPath('data.lines.1.price_type', 'wholesale')
            ->assertJsonPath('data.total', '800.00');

        quote(['coupon_code' => Coupon::factory()->create()->code])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'COUPON_INVALID')
            ->assertJsonPath('details.reason', 'traders_not_allowed');
    });

    it('never shows wholesale to a retail customer', function () {
        fillCart($this->user, [checkoutVariant(['wholesale_price' => '77.77'])->id => 20]);

        expect(quote()->assertOk()->getContent())->not->toContain('77.77')->not->toContain('wholesale_hint');
    });

    it('refuses a trader still pending review', function () {
        $pending = User::factory()->trader(TraderStatus::Pending)->create();
        $pending->traderProfile->update(['source' => TraderSource::Signup]);
        fillCart($pending, [checkoutVariant()->id => 1]);

        quote()->assertForbidden()->assertJsonPath('code', 'TRADER_PENDING');
        $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.can_checkout', false);
    });

    it('lets a signup trader who was rejected and applied again order at retail meanwhile', function () {
        $returning = User::factory()->trader(TraderStatus::Pending)->create();
        $profile = $returning->traderProfile;
        $profile->update(['source' => TraderSource::Signup]);
        TraderStatusHistory::factory()->for($profile)->create(['from_status' => TraderStatus::Pending, 'to_status' => TraderStatus::Rejected]);
        TraderStatusHistory::factory()->for($profile)->create(['from_status' => TraderStatus::Rejected, 'to_status' => TraderStatus::Pending]);
        fillCart($returning, [checkoutVariant()->id => 1]);

        quote()->assertOk()->assertJsonPath('data.lines.0.price_type', 'retail');
        $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.can_checkout', true);
    });

    it('refuses with each conflict', function (Closure $setup, int $status, string $code) {
        fillCart($this->user, [checkoutVariant()->id => 1]);
        $input = $setup() ?? [];

        quote($input)->assertStatus($status)->assertJsonPath('code', $code);
    })->with([
        'a governorate without delivery' => [fn () => ['governorate_id' => Governorate::factory()->deliveryDisabled()->create()->id], 409, 'GOVERNORATE_DISABLED'],
        'a governorate that does not exist' => [fn () => ['governorate_id' => 999999], 409, 'GOVERNORATE_DISABLED'],
        'ShamCash disabled' => [function () {
            app(SettingsService::class)->set(SettingsService::PAYMENT_METHODS, ['cod' => true, 'shamcash' => false]);

            return ['payment_method' => 'shamcash'];
        }, 409, 'PAYMENT_METHOD_DISABLED'],
        'an unknown coupon' => [fn () => ['coupon_code' => 'NOPE'], 422, 'COUPON_INVALID'],
    ]);

    it('refuses an archived line with its status', function () {
        $variant = checkoutVariant();
        fillCart($this->user, [$variant->id => 1]);
        $variant->update(['status' => VariantStatus::Archived]);

        quote()->assertStatus(409)
            ->assertJsonPath('code', 'ITEM_UNAVAILABLE')
            ->assertJsonPath('details.lines.0', ['variant_id' => $variant->id, 'status' => 'removed']);
    });

    it('refuses a line asking for more than is left, without saying how many are left', function () {
        $variant = checkoutVariant(['stock_qty' => 2]);
        fillCart($this->user, [$variant->id => 3]);

        $response = quote()->assertStatus(409)
            ->assertJsonPath('code', 'ITEM_UNAVAILABLE')
            ->assertJsonPath('details.lines.0', ['variant_id' => $variant->id, 'status' => 'not_enough_stock']);
        expect($response->getContent())->not->toContain('stock_qty');

        $variant->update(['stock_qty' => 3]);
        quote()->assertOk();
    });

    it('refuses to place the order when the stock ran short after the quote', function () {
        $variant = checkoutVariant(['stock_qty' => 5]);
        fillCart($this->user, [$variant->id => 3]);
        $hash = quote()->assertOk()->json('data.quote_hash');
        $variant->update(['stock_qty' => 2]);

        $this->postJson('/api/v1/orders', [
            'idempotency_key' => fake()->uuid(), 'quote_hash' => $hash, 'payment_method' => 'cod',
            'governorate_id' => $this->governorate->id, 'district_other' => 'المزة', 'address_line' => 'شارع الثورة 12',
            'lat' => 33.51, 'lng' => 36.29, 'customer_name' => 'أحمد', 'customer_phone' => '0944123456',
        ])->assertStatus(409)->assertJsonPath('details.lines.0.status', 'not_enough_stock');

        expect($this->user->orders()->count())->toBe(0);
    });

    it('refuses an empty cart', function () {
        $this->withToken($this->user->createToken('store', ['store'])->plainTextToken);

        quote()->assertUnprocessable()->assertJsonPath('code', 'VALIDATION_FAILED')->assertJsonPath('details.cart.0', 'empty');
    });

    it('limits quotes to 30 a minute per user', function () {
        fillCart($this->user, [checkoutVariant()->id => 1]);

        foreach (range(1, 30) as $i) {
            quote()->assertOk();
        }

        quote()->assertStatus(429)->assertJsonPath('code', 'TOO_MANY_REQUESTS');
    });
});
