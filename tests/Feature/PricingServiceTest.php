<?php

use App\Enums\CartLineStatus;
use App\Enums\TraderStatus;
use App\Enums\VariantStatus;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Models\Variant;
use App\Services\PricingService;

/**
 * A visible, publishable product in $category (a new visible category when null).
 *
 * @param  array<string, mixed>  $attributes
 */
function pricingProduct(?Category $category = null, array $attributes = []): Product
{
    return Product::factory()
        ->for($category ?? Category::factory()->create())
        ->create(['is_visible' => true, 'is_publishable' => true, ...$attributes]);
}

/**
 * @param  array<string, mixed>  $attributes
 */
function pricingVariant(Product $product, array $attributes = []): Variant
{
    return Variant::factory()->for($product)->create([
        'combination_key' => fake()->unique()->numerify('key-#####'),
        'retail_price' => '100.00',
        'wholesale_price' => null,
        'compare_at_price' => null,
        ...$attributes,
    ]);
}

beforeEach(function () {
    $this->pricing = app(PricingService::class);
});

describe('wholesaleFor', function () {
    it('returns null for a product excluded from wholesale, even with a manual price', function () {
        $variant = pricingVariant(pricingProduct(attributes: ['wholesale_excluded' => true]), ['wholesale_price' => '90.00']);

        expect($this->pricing->wholesaleFor($variant))->toBeNull();
    });

    it('prefers the manual wholesale price over the category discount', function () {
        $category = Category::factory()->create(['wholesale_discount_pct' => '5.00']);
        $variant = pricingVariant(pricingProduct($category), ['wholesale_price' => '91.00']);

        expect($this->pricing->wholesaleFor($variant))->toBe('91.00');
    });

    it('prefers the subcategory discount over the parent category discount', function () {
        $parent = Category::factory()->create(['wholesale_discount_pct' => '5.00']);
        $child = Category::factory()->for($parent, 'parent')->create(['wholesale_discount_pct' => '10.00']);

        expect($this->pricing->wholesaleFor(pricingVariant(pricingProduct($child))))->toBe('90.00');
    });

    it('falls back to the parent category discount', function () {
        $parent = Category::factory()->create(['wholesale_discount_pct' => '5.00']);
        $child = Category::factory()->for($parent, 'parent')->create();

        expect($this->pricing->wholesaleFor(pricingVariant(pricingProduct($child))))->toBe('95.00');
    });

    it('returns null when there is no manual price and no discount', function () {
        expect($this->pricing->wholesaleFor(pricingVariant(pricingProduct())))->toBeNull();
    });

    it('rounds the discounted price', function (string $retail, string $expected) {
        $category = Category::factory()->create(['wholesale_discount_pct' => '5.00']);

        expect($this->pricing->wholesaleFor(pricingVariant(pricingProduct($category), ['retail_price' => $retail])))->toBe($expected);
    })->with([
        '850 at 5% is 807.5, rounded to a whole unit' => ['850.00', '808.00'],
        '3.00 at 5% is 2.85, rounded to a quarter' => ['3.00', '2.75'],
    ]);
});

it('takes the wholesale minimum from the product, then the subcategory, then the parent, else 1', function (?int $productMin, ?int $childMin, ?int $parentMin, int $expected) {
    $parent = Category::factory()->create(['wholesale_min_qty' => $parentMin]);
    $child = Category::factory()->for($parent, 'parent')->create(['wholesale_min_qty' => $childMin]);

    expect($this->pricing->minQtyFor(pricingProduct($child, ['wholesale_min_qty' => $productMin])->fresh()))->toBe($expected);
})->with([
    'product' => [2, 5, 10, 2],
    'subcategory' => [null, 5, 10, 5],
    'parent' => [null, null, 10, 10],
    'default' => [null, null, null, 1],
]);

describe('priceLines', function () {
    it('adds up all variants of a product to reach its minimum', function () {
        $product = pricingProduct(attributes: ['wholesale_min_qty' => 3]);
        $black128 = pricingVariant($product, ['wholesale_price' => '90.00']);
        $white256 = pricingVariant($product, ['retail_price' => '120.00', 'wholesale_price' => '110.00']);
        $trader = User::factory()->trader(TraderStatus::Approved)->create();

        $cart = $this->pricing->priceLines($trader, [
            ['variant_id' => $black128->id, 'qty' => 2],
            ['variant_id' => $white256->id, 'qty' => 1],
        ]);

        expect($cart->toArray())->toBe([
            'lines' => [
                ['variant_id' => $black128->id, 'qty' => 2, 'unit_price' => '90.00', 'price_type' => 'wholesale', 'line_total' => '180.00', 'status' => 'ok'],
                ['variant_id' => $white256->id, 'qty' => 1, 'unit_price' => '110.00', 'price_type' => 'wholesale', 'line_total' => '110.00', 'status' => 'ok'],
            ],
            'subtotal' => '290.00',
        ]);
    });

    it('prices a product below its minimum at retail with a hint, keeping another product wholesale', function () {
        $short = pricingVariant(pricingProduct(attributes: ['wholesale_min_qty' => 5]), ['wholesale_price' => '90.00']);
        $reached = pricingVariant(pricingProduct(attributes: ['wholesale_min_qty' => 2]), ['retail_price' => '20.00', 'wholesale_price' => '18.00']);
        $trader = User::factory()->trader(TraderStatus::Approved)->create();

        $cart = $this->pricing->priceLines($trader, [
            ['variant_id' => $short->id, 'qty' => 2],
            ['variant_id' => $reached->id, 'qty' => 2],
        ])->toArray();

        expect($cart['lines'][0])->toMatchArray([
            'unit_price' => '100.00',
            'price_type' => 'retail',
            'wholesale_hint' => ['qty_needed' => 3, 'wholesale_unit_price' => '90.00'],
        ])
            ->and($cart['lines'][1])->toMatchArray(['unit_price' => '18.00', 'price_type' => 'wholesale'])
            ->and($cart['lines'][1])->not->toHaveKey('wholesale_hint')
            ->and($cart['subtotal'])->toBe('236.00');
    });

    it('leaves unavailable and removed lines out of the subtotal and the product quantity', function () {
        $product = pricingProduct(attributes: ['wholesale_min_qty' => 3]);
        $ok = pricingVariant($product, ['wholesale_price' => '90.00']);
        $unavailable = pricingVariant($product, ['is_available' => false]);
        $archived = pricingVariant($product, ['status' => VariantStatus::Archived]);
        $hidden = pricingVariant(pricingProduct(attributes: ['is_visible' => false]));
        $inHiddenCategory = pricingVariant(pricingProduct(Category::factory()->create(['is_visible' => false])));
        $unpriced = pricingVariant(pricingProduct(), ['retail_price' => null]);
        $trader = User::factory()->trader(TraderStatus::Approved)->create();

        $cart = $this->pricing->priceLines($trader, [
            ['variant_id' => $ok->id, 'qty' => 1],
            ['variant_id' => $unavailable->id, 'qty' => 5],
            ['variant_id' => $archived->id, 'qty' => 5],
            ['variant_id' => $hidden->id, 'qty' => 1],
            ['variant_id' => $inHiddenCategory->id, 'qty' => 1],
            ['variant_id' => $unpriced->id, 'qty' => 1],
            ['variant_id' => 999999, 'qty' => 1],
        ]);

        expect(collect($cart->lines)->map(fn ($line) => $line->status)->all())->toBe([
            CartLineStatus::Ok, CartLineStatus::Unavailable, CartLineStatus::Removed, CartLineStatus::Removed,
            CartLineStatus::Removed, CartLineStatus::Removed, CartLineStatus::Removed,
        ])
            ->and($cart->lines[0]->priceType->value)->toBe('retail')
            ->and($cart->lines[0]->wholesaleHint)->toBe(['qty_needed' => 2, 'wholesale_unit_price' => '90.00'])
            ->and($cart->lines[1]->unitPrice)->toBeNull()
            ->and($cart->subtotal)->toBe('100.00');
    });

    it('prices every line at retail for a viewer who is not an approved trader', function () {
        $variant = pricingVariant(pricingProduct(attributes: ['wholesale_min_qty' => 1]), ['wholesale_price' => '90.00']);

        $line = $this->pricing->priceLines(User::factory()->trader(TraderStatus::Pending)->create(), [
            ['variant_id' => $variant->id, 'qty' => 3],
        ])->toArray()['lines'][0];

        expect($line)->toBe([
            'variant_id' => $variant->id, 'qty' => 3, 'unit_price' => '100.00', 'price_type' => 'retail', 'line_total' => '300.00', 'status' => 'ok',
        ]);
    });
});

describe('priceForViewer', function () {
    it('never exposes wholesale data to viewers who are not approved traders', function (?User $viewer) {
        $variant = pricingVariant(pricingProduct(attributes: ['wholesale_min_qty' => 2]), ['wholesale_price' => '87.00', 'compare_at_price' => '120.00']);

        $view = $this->pricing->priceForViewer($variant, $viewer);

        expect($view)->toBe(['price' => '100.00', 'price_type' => 'retail', 'compare_at_price' => '120.00', 'discount_pct' => 17])
            ->and(collect($view)->keys()->filter(fn (string $key) => str_contains($key, 'wholesale')))->toBeEmpty()
            ->and($view)->not->toContain('87.00');
    })->with([
        'guest' => fn () => null,
        'customer' => fn () => User::factory()->customer()->create(),
        'pending trader' => fn () => User::factory()->trader(TraderStatus::Pending)->create(),
        'rejected trader' => fn () => User::factory()->trader(TraderStatus::Rejected)->create(),
        'suspended trader' => fn () => User::factory()->trader(TraderStatus::Suspended)->create(),
        'blocked approved trader' => fn () => User::factory()->trader(TraderStatus::Approved)->blocked()->create(),
    ]);

    it('gives an approved trader the wholesale price and minimum, without the compare-at price', function () {
        $variant = pricingVariant(pricingProduct(attributes: ['wholesale_min_qty' => 2]), ['wholesale_price' => '87.00', 'compare_at_price' => '120.00']);

        expect($this->pricing->priceForViewer($variant, User::factory()->trader(TraderStatus::Approved)->create()))
            ->toBe(['price' => '87.00', 'price_type' => 'wholesale', 'wholesale_min_qty' => 2]);
    });

    it('gives an approved trader the retail price when the product has no wholesale price', function () {
        $variant = pricingVariant(pricingProduct(attributes: ['wholesale_excluded' => true]), ['wholesale_price' => '87.00']);

        expect($this->pricing->priceForViewer($variant, User::factory()->trader(TraderStatus::Approved)->create()))
            ->toBe(['price' => '100.00', 'price_type' => 'retail', 'wholesale_min_qty' => 1]);
    });

    it('omits a compare-at price that is not above the price', function () {
        $variant = pricingVariant(pricingProduct(), ['compare_at_price' => '100.00']);

        expect($this->pricing->priceForViewer($variant, null))->toBe(['price' => '100.00', 'price_type' => 'retail']);
    });
});

it('stops treating a trader as approved as soon as the profile is suspended', function () {
    $trader = User::factory()->trader(TraderStatus::Approved)->create();
    expect($this->pricing->isApprovedTrader($trader))->toBeTrue();

    $trader->traderProfile->update(['status' => TraderStatus::Suspended]);

    expect($this->pricing->isApprovedTrader($trader))->toBeFalse();
});
