<?php

use App\Jobs\RecomputeBrandProducts;
use App\Jobs\RecomputeCategoryProducts;
use App\Jobs\RecomputeOptionValueProducts;
use App\Models\Brand;
use App\Models\Category;
use App\Models\OptionType;
use App\Models\OptionValue;
use App\Models\Product;
use App\Models\User;
use App\Models\Variant;
use App\Services\ProductDisplayService;
use App\Services\SettingsService;
use Illuminate\Support\Facades\DB;

/**
 * Counts the queries $work runs.
 */
function queriesRunBy(Closure $work): int
{
    $count = 0;
    DB::listen(function () use (&$count): void {
        $count++;
    });
    $work();

    return $count;
}

/**
 * $count products of one brand and category whose single variant uses $value.
 *
 * @return list<Product>
 */
function productsUsing(OptionValue $value, Brand $brand, Category $category, int $count): array
{
    return collect(range(1, $count))->map(function () use ($value, $brand, $category): Product {
        $product = Product::factory()->create(['brand_id' => $brand->id, 'category_id' => $category->id]);
        Variant::factory()->for($product)->create(['combination_key' => (string) $value->id])->values()->attach($value->id);
        app(ProductDisplayService::class)->recompute($product);

        return $product;
    })->all();
}

describe('renames rebuild the search text in a few queries', function () {
    beforeEach(function () {
        $this->value = OptionValue::factory()->for(OptionType::factory())->create(['name_ar' => 'أسود', 'name_en' => 'Black']);
        $this->brand = Brand::factory()->create(['name_ar' => 'سامسونج', 'name_en' => 'Samsung']);
        $this->category = Category::factory()->create(['name_ar' => 'هواتف', 'name_en' => 'Phones']);
        $this->products = productsUsing($this->value, $this->brand, $this->category, 30);
    });

    it('for an option value', function () {
        $this->value->update(['name_ar' => 'فحمي', 'name_en' => 'Charcoal']);

        $queries = queriesRunBy(fn () => app()->call([new RecomputeOptionValueProducts($this->value->id), 'handle']));

        expect($queries)->toBeLessThan(10);
        foreach ($this->products as $product) {
            expect($product->fresh()->search_text)->toContain('فحمي')->toContain('charcoal')->not->toContain('black');
        }
    });

    it('for a brand', function () {
        $this->brand->update(['name_en' => 'Galaxy Corp']);

        $queries = queriesRunBy(fn () => app()->call([new RecomputeBrandProducts($this->brand->id), 'handle']));

        expect($queries)->toBeLessThan(10)
            ->and($this->products[29]->fresh()->search_text)->toContain('galaxy')->not->toContain('samsung');
    });

    it('for a category name, matching what recompute() writes', function () {
        $this->category->update(['name_ar' => 'جوالات']);

        $queries = queriesRunBy(fn () => app()->call([new RecomputeCategoryProducts($this->category->id, false), 'handle']));
        $refreshed = $this->products[0]->fresh()->search_text;
        app(ProductDisplayService::class)->recompute($this->products[0]->fresh());

        expect($queries)->toBeLessThan(10)
            ->and($refreshed)->toContain('جوالات')
            ->and($this->products[0]->fresh()->search_text)->toBe($refreshed);
    });
});

it('saves a new order in one statement', function () {
    $brands = Brand::factory()->count(20)->create();
    $owner = User::factory()->owner()->create();
    $this->withToken($owner->createToken('admin', ['admin'])->plainTextToken);
    $ids = $brands->pluck('id')->reverse()->values()->all();

    $updates = 0;
    DB::listen(function ($query) use (&$updates): void {
        $updates += str_starts_with($query->sql, 'update `brands`') ? 1 : 0;
    });
    $this->putJson(route('admin.brands.sort'), ['ids' => $ids])->assertNoContent();

    expect($updates)->toBe(1)
        ->and(Brand::query()->orderBy('sort')->pluck('id')->all())->toBe($ids);
});

it('reads a setting once per instance and forgets it when it changes', function () {
    $settings = app(SettingsService::class);
    $settings->set(SettingsService::PAYMENT_METHODS, ['cod' => true, 'shamcash' => false]);

    expect($settings->get(SettingsService::PAYMENT_METHODS))->toBe(['cod' => true, 'shamcash' => false])
        ->and(app(SettingsService::class))->toBe($settings);

    $settings->set(SettingsService::PAYMENT_METHODS, ['cod' => false, 'shamcash' => true]);
    expect($settings->get(SettingsService::PAYMENT_METHODS))->toBe(['cod' => false, 'shamcash' => true]);
});
