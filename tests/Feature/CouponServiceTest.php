<?php

use App\Enums\CouponScope;
use App\Enums\CouponUsageStatus;
use App\Enums\TraderStatus;
use App\Exceptions\ApiException;
use App\Models\Category;
use App\Models\Coupon;
use App\Models\CouponUsage;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Models\Variant;
use App\Services\CouponService;
use App\Services\Pricing\PricedCart;
use App\Services\PricingService;

beforeEach(function () {
    $this->coupons = app(CouponService::class);
    $this->customer = User::factory()->customer()->create();
});

/**
 * A sellable variant at the given retail price.
 *
 * @param  array<string, mixed>  $variant
 */
function couponVariant(string $price, array $variant = [], ?Category $category = null): Variant
{
    $product = Product::factory()->create([
        'is_visible' => true,
        'is_publishable' => true,
        'category_id' => ($category ?? Category::factory()->create())->id,
    ]);

    return Variant::factory()->for($product)->create(['retail_price' => $price, 'wholesale_price' => null, ...$variant]);
}

/**
 * @param  array<int, int>  $lines  qty per variant id
 */
function pricedCart(array $lines, ?User $user = null): PricedCart
{
    return app(PricingService::class)->priceLines($user, collect($lines)->map(fn (int $qty, int $id) => ['variant_id' => $id, 'qty' => $qty])->values());
}

function couponReason(Closure $call): ?string
{
    try {
        $call();
    } catch (ApiException $e) {
        expect($e->httpStatus)->toBe(422);

        return $e->details['reason'];
    }

    return null;
}

it('accepts the code in any case and computes the discount', function () {
    Coupon::factory()->create(['code' => 'SAVE10', 'pct' => '10.00']);
    $variant = couponVariant('100.00');

    $result = $this->coupons->evaluate(' save10 ', $this->customer, pricedCart([$variant->id => 2]));

    expect($result->discountTotal)->toBe('20.00')
        ->and($result->coupon->pct)->toBe('10.00')
        ->and($result->eligibleVariantIds)->toBe([$variant->id]);
});

it('rounds the discount by the money rule', function (string $price, string $pct, string $discount) {
    Coupon::factory()->create(['code' => 'ROUND', 'pct' => $pct]);

    expect($this->coupons->evaluate('ROUND', $this->customer, pricedCart([couponVariant($price)->id => 1]))->discountTotal)->toBe($discount);
})->with([
    '37.40 at 10% → 3.75' => ['37.40', '10.00', '3.75'],
    '300 at 15% → 45.00' => ['300.00', '15.00', '45.00'],
]);

it('refuses with each reason', function (Closure $setup, string $reason) {
    $variant = couponVariant('100.00');
    $user = $setup() ?? $this->customer;

    expect(couponReason(fn () => $this->coupons->evaluate('CODE', $user, pricedCart([$variant->id => 1], $user))))->toBe($reason);
})->with([
    'not_found' => [fn () => null, 'not_found'],
    'inactive' => [fn () => couponCode(['is_active' => false]), 'inactive_period'],
    'not started' => [fn () => couponCode(['starts_at' => now()->addDay()]), 'inactive_period'],
    'ended' => [fn () => couponCode(['ends_at' => now()->subMinute()]), 'inactive_period'],
    'exhausted' => [fn () => couponCode(['max_uses' => 2, 'uses_count' => 2]), 'exhausted'],
    'already_used' => [function () {
        $coupon = Coupon::factory()->create(['code' => 'CODE', 'once_per_customer' => true]);
        $order = Order::factory()->create(['user_id' => test()->customer->id]);
        CouponUsage::create(['coupon_id' => $coupon->id, 'user_id' => test()->customer->id, 'order_id' => $order->id, 'status' => CouponUsageStatus::Active]);

        return null;
    }, 'already_used'],
    'traders_not_allowed' => [function () {
        couponCode();

        return User::factory()->trader(TraderStatus::Approved)->create();
    }, 'traders_not_allowed'],
    'no_eligible_items' => [fn () => couponCode(['scope' => CouponScope::Category, 'category_id' => Category::factory()->create()->id]), 'no_eligible_items'],
    'min_subtotal' => [fn () => couponCode(['min_subtotal' => '150.00']), 'min_subtotal'],
]);

/**
 * Creates the coupon CODE; returns no user, so the test uses the retail customer.
 *
 * @param  array<string, mixed>  $attributes
 */
function couponCode(array $attributes = []): ?User
{
    Coupon::factory()->create(['code' => 'CODE', ...$attributes]);

    return null;
}

it('reports the minimum with min_subtotal', function () {
    Coupon::factory()->create(['code' => 'MIN', 'min_subtotal' => '150.00']);

    try {
        $this->coupons->evaluate('MIN', $this->customer, pricedCart([couponVariant('100.00')->id => 1]));
    } catch (ApiException $e) {
        expect($e->details)->toBe(['reason' => 'min_subtotal', 'min_subtotal' => '150.00']);
    }
});

it('lets a used once-per-customer coupon be used again after its use was returned', function () {
    $coupon = Coupon::factory()->create(['code' => 'AGAIN']);
    $order = Order::factory()->create(['user_id' => $this->customer->id]);
    CouponUsage::create(['coupon_id' => $coupon->id, 'user_id' => $this->customer->id, 'order_id' => $order->id, 'status' => CouponUsageStatus::Returned]);

    expect($this->coupons->evaluate('AGAIN', $this->customer, pricedCart([couponVariant('100.00')->id => 1]))->discountTotal)->toBe('10.00');
});

it('covers the subcategories of a main category coupon, and skips discounted lines', function () {
    $main = Category::factory()->create();
    $child = Category::factory()->create(['parent_id' => $main->id]);
    $inChild = couponVariant('100.00', [], $child);
    $inMain = couponVariant('50.00', [], $main);
    $discounted = couponVariant('100.00', ['compare_at_price' => '120.00'], $child);
    $elsewhere = couponVariant('100.00');
    Coupon::factory()->create(['code' => 'CAT', 'pct' => '10.00', 'scope' => CouponScope::Category, 'category_id' => $main->id]);

    $result = $this->coupons->evaluate('CAT', $this->customer, pricedCart([$inChild->id => 1, $inMain->id => 1, $discounted->id => 1, $elsewhere->id => 1]));

    expect($result->eligibleVariantIds)->toEqualCanonicalizing([$inChild->id, $inMain->id])
        ->and($result->discountTotal)->toBe('15.00');
});

it('a subcategory coupon does not cover its parent', function () {
    $main = Category::factory()->create();
    $child = Category::factory()->create(['parent_id' => $main->id]);
    Coupon::factory()->create(['code' => 'SUB', 'scope' => CouponScope::Category, 'category_id' => $child->id]);

    expect(couponReason(fn () => $this->coupons->evaluate('SUB', $this->customer, pricedCart([couponVariant('100.00', [], $main)->id => 1]))))->toBe('no_eligible_items');
});

describe('reserve and release', function () {
    it('lets only one of two orders take the last use', function () {
        $coupon = Coupon::factory()->create(['code' => 'ONCE', 'max_uses' => 1, 'once_per_customer' => false]);
        $cart = pricedCart([couponVariant('100.00')->id => 1]);
        $first = Order::factory()->create(['user_id' => $this->customer->id]);
        $second = Order::factory()->create();

        $this->coupons->reserve('ONCE', $this->customer, $cart, $first);

        expect(couponReason(fn () => $this->coupons->reserve('ONCE', $second->user, $cart, $second)))->toBe('exhausted')
            ->and($coupon->fresh()->uses_count)->toBe(1)
            ->and(CouponUsage::where('coupon_id', $coupon->id)->count())->toBe(1);
    });

    it('returns the use of a cancelled order once', function () {
        $coupon = Coupon::factory()->create(['code' => 'BACK']);
        $order = Order::factory()->create(['user_id' => $this->customer->id]);
        $this->coupons->reserve('BACK', $this->customer, pricedCart([couponVariant('100.00')->id => 1]), $order);

        $this->coupons->release($order);
        $this->coupons->release($order);

        expect($coupon->fresh()->uses_count)->toBe(0)
            ->and(CouponUsage::firstWhere('order_id', $order->id)->status)->toBe(CouponUsageStatus::Returned);
    });
});

describe('types and wholesale (REQ13)', function () {
    it('takes a fixed amount off the eligible products, never more than their total', function () {
        $category = Category::factory()->create();
        $inside = couponVariant('30.00', [], $category);
        $outside = couponVariant('100.00');
        $cart = pricedCart([$inside->id => 1, $outside->id => 1]);
        $coupon = Coupon::factory()->create(['type' => 'fixed', 'pct' => null, 'amount' => '12.35']);
        $onCategory = Coupon::factory()->create(['type' => 'fixed', 'pct' => null, 'amount' => '50.00', 'scope' => 'category', 'category_id' => $category->id]);

        expect(app(CouponService::class)->evaluate($coupon->code, null, $cart)->discountTotal)->toBe('12.35')
            ->and(app(CouponService::class)->evaluate($onCategory->code, null, $cart)->discountTotal)->toBe('30.00');
    });

    it('caps a percentage at max_discount', function (string $cap, string $discount) {
        $cart = pricedCart([couponVariant('200.00')->id => 1]);
        $coupon = Coupon::factory()->create(['pct' => '50.00', 'max_discount' => $cap]);

        expect(app(CouponService::class)->evaluate($coupon->code, null, $cart)->discountTotal)->toBe($discount);
    })->with(['reached' => ['20.10', '20.10'], 'not reached' => ['150.00', '100.00']]);

    it('lets an approved trader use a coupon for all, on the wholesale price', function () {
        $trader = User::factory()->trader()->create();
        $variant = couponVariant('100.00', ['wholesale_price' => '80.00', 'compare_at_price' => '120.00']);
        $cart = pricedCart([$variant->id => 1], $trader);
        $all = Coupon::factory()->create(['applies_to' => 'all']);
        $retail = Coupon::factory()->create();

        expect(app(CouponService::class)->evaluate($all->code, $trader, $cart)->discountTotal)->toBe('8.00')
            ->and(couponReason(fn () => app(CouponService::class)->evaluate($retail->code, $trader, $cart)))->toBe('traders_not_allowed')
            // The same variant is already discounted at retail, so a customer gets nothing off it.
            ->and(couponReason(fn () => app(CouponService::class)->evaluate($all->code, null, pricedCart([$variant->id => 1]))))->toBe('no_eligible_items');
    });
});
