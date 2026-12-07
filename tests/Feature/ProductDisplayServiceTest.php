<?php

use App\Enums\VariantStatus;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\Variant;
use App\Services\ProductDisplayService;

function recompute(Product $product): Product
{
    app(ProductDisplayService::class)->recompute($product);

    return $product->fresh();
}

function productWithImage(array $attributes = []): Product
{
    $product = Product::factory()->create($attributes);
    ProductImage::factory()->for($product)->create();

    return $product;
}

it('displays the first available variant when the first one is unavailable', function () {
    $product = productWithImage();
    Variant::factory()->for($product)->create(['combination_key' => 'a', 'sort' => 0, 'retail_price' => '100.00', 'is_available' => false]);
    $second = Variant::factory()->for($product)->create(['combination_key' => 'b', 'sort' => 1, 'retail_price' => '120.00', 'compare_at_price' => '150.00']);

    $product = recompute($product);

    expect($product->display_variant_id)->toBe($second->id)
        ->and($product->display_retail_price)->toBe('120.00')
        ->and($product->display_compare_at_price)->toBe('150.00')
        ->and($product->is_available)->toBeTrue();
});

it('falls back to the first variant and marks the product unavailable when nothing is available', function () {
    $product = productWithImage();
    $first = Variant::factory()->for($product)->create(['combination_key' => 'a', 'sort' => 0, 'retail_price' => '100.00', 'is_available' => false]);
    Variant::factory()->for($product)->create(['combination_key' => 'b', 'sort' => 1, 'retail_price' => '90.00', 'is_available' => false]);

    $product = recompute($product);

    expect($product->display_variant_id)->toBe($first->id)
        ->and($product->display_retail_price)->toBe('100.00')
        ->and($product->is_available)->toBeFalse()
        ->and($product->is_publishable)->toBeTrue();
});

it('ignores archived and unpriced variants', function () {
    $product = productWithImage();
    Variant::factory()->for($product)->create(['combination_key' => 'a', 'sort' => 0, 'status' => VariantStatus::Archived]);
    Variant::factory()->for($product)->create(['combination_key' => 'b', 'sort' => 1, 'retail_price' => null]);
    $priced = Variant::factory()->for($product)->create(['combination_key' => 'c', 'sort' => 2, 'retail_price' => '75.00']);

    expect(recompute($product)->display_variant_id)->toBe($priced->id);
});

it('computes the display wholesale price from the category discount', function () {
    $product = productWithImage(['category_id' => Category::factory()->create(['wholesale_discount_pct' => '10.00'])->id]);
    Variant::factory()->for($product)->create(['retail_price' => '100.00', 'wholesale_price' => null]);

    expect(recompute($product)->display_wholesale_price)->toBe('90.00');
});

it('reports every missing publishing requirement and is not publishable', function (Closure $setup, string $missing) {
    $product = productWithImage();
    Variant::factory()->for($product)->create(['retail_price' => '100.00']);
    $setup($product);

    $product = recompute($product);

    expect(app(ProductDisplayService::class)->missingRequirements($product))->toBe([$missing])
        ->and($product->is_publishable)->toBeFalse()
        ->and($product->display_variant_id === null)->toBe($missing === 'priced_variant');
})->with([
    'image' => [fn (Product $product) => $product->images()->delete(), 'image'],
    'priced variant' => [fn (Product $product) => $product->variants()->update(['retail_price' => null]), 'priced_variant'],
    'arabic name' => [fn (Product $product) => $product->forceFill(['name_ar' => ' '])->saveQuietly(), 'name_ar'],
]);

it('sets published_at the first time the product is visible and publishable, and never again', function () {
    $product = productWithImage(['is_visible' => true]);
    Variant::factory()->for($product)->create(['retail_price' => '100.00']);

    $this->travelTo(now()->subDay());
    $publishedAt = recompute($product)->published_at;
    $this->travelBack();

    $product->forceFill(['is_visible' => false])->saveQuietly();
    recompute($product);
    $product->forceFill(['is_visible' => true])->saveQuietly();

    expect($publishedAt)->not->toBeNull()
        ->and(recompute($product)->published_at->equalTo($publishedAt))->toBeTrue();
});

it('writes the normalized search text', function () {
    $category = Category::factory()->create(['name_ar' => 'كاميرات', 'name_en' => 'Cameras']);
    $product = productWithImage(['name_ar' => 'كاميرا إطلالة', 'name_en' => 'Dome Camera', 'model_number' => 'DS-2CD1043', 'category_id' => $category->id]);

    expect(recompute($product)->search_text)->toBe('كاميرا اطلاله dome camera ds 2cd1043 كاميرات cameras ds2cd1043');
});

it('shows only visible publishable products of visible categories in the store', function () {
    $hiddenParent = Category::factory()->create(['is_visible' => false]);
    $visible = Product::factory()->published()->create();
    Product::factory()->published()->create(['is_visible' => false]);
    Product::factory()->published()->create(['category_id' => Category::factory()->create(['is_visible' => false])->id]);
    Product::factory()->published()->create(['category_id' => Category::factory()->create(['parent_id' => $hiddenParent->id])->id]);
    Product::factory()->create(['is_visible' => true, 'is_publishable' => false]);

    expect(Product::visibleInStore()->pluck('id')->all())->toBe([$visible->id]);
});
