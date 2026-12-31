<?php

use App\Enums\TraderStatus;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\User;
use App\Models\Variant;
use App\Services\Catalog\BrandService;
use App\Services\ProductDisplayService;
use Illuminate\Support\Arr;

beforeEach(function () {
    $this->withHeader('Accept-Language', '');
    $this->category = Category::factory()->create(['name_ar' => 'إكسسوارات', 'name_en' => 'Accessories']);
});

/**
 * A published product with one image and one variant, its search text built by recompute().
 *
 * @param  array<string, mixed>  $attributes
 * @param  array<string, mixed>  $variant
 */
function searchable(array $attributes = [], array $variant = []): Product
{
    $product = Product::factory()->create(['is_visible' => true, 'category_id' => test()->category->id, ...$attributes]);
    ProductImage::factory()->for($product)->create();
    Variant::factory()->for($product)->create(['wholesale_price' => null, ...$variant]);
    app(ProductDisplayService::class)->recompute($product);

    return $product->fresh();
}

/**
 * @return list<int>
 */
function searchIds(string $query): array
{
    return Arr::pluck(test()->getJson('/api/v1/search?'.http_build_query(['q' => $query]))->assertOk()->json('data'), 'id');
}

describe('matching', function () {
    it('unifies alef forms and teh marbuta', function () {
        $iphone = searchable(['name_ar' => 'آيفون 15', 'name_en' => null]);
        $charger = searchable(['name_ar' => 'شاحنة سريعة', 'name_en' => null]);

        expect(searchIds('ايفون'))->toBe([$iphone->id])
            ->and(searchIds('شاحنه'))->toBe([$charger->id]);
    });

    it('finds a model number by its digits, joined or with its separator', function () {
        $galaxy = searchable(['name_ar' => 'سامسونج جالكسي', 'name_en' => 'Galaxy', 'model_number' => 'SM-A55']);
        searchable(['name_ar' => 'سماعة', 'name_en' => 'Earbuds', 'model_number' => 'XB-100']);

        expect(searchIds('٥٥'))->toBe([$galaxy->id])
            ->and(searchIds('sma55'))->toBe([$galaxy->id])
            ->and(searchIds('SM-A55'))->toBe([$galaxy->id]);
    });

    it('finds an Arabic-named product by its English name', function () {
        $product = searchable(['name_ar' => 'ساعة ذكية', 'name_en' => 'Smart Watch']);

        expect(searchIds('smart watch'))->toBe([$product->id]);
    });

    it('requires every word, then falls back to any word', function () {
        $black = searchable(['name_ar' => 'غطاء أسود', 'name_en' => null]);
        $white = searchable(['name_ar' => 'غطاء أبيض', 'name_en' => null]);

        expect(searchIds('غطاء اسود'))->toBe([$black->id])
            ->and(searchIds('اسود ابيض'))->toEqualCanonicalizing([$black->id, $white->id]);
    });

    it('ranks the exact model number first', function () {
        searchable(['name_ar' => 'حافظة a55', 'name_en' => 'A55 case', 'model_number' => 'CS-1']);
        $phone = searchable(['name_ar' => 'هاتف', 'name_en' => 'Phone', 'model_number' => 'A55']);

        expect(searchIds('a55')[0])->toBe($phone->id);
    });

    it('searches the brand and category names, and follows a brand rename', function () {
        $brand = Brand::factory()->create(['name_ar' => 'أنكر', 'name_en' => 'Anker']);
        $product = searchable(['name_ar' => 'شاحن', 'name_en' => null, 'brand_id' => $brand->id]);

        expect(searchIds('anker'))->toBe([$product->id])
            ->and(searchIds('اكسسوارات'))->toBe([$product->id]);

        app(BrandService::class)->update($brand, ['name_en' => 'Ugreen']);

        expect(searchIds('ugreen'))->toBe([$product->id])
            ->and(searchIds('anker'))->toBe([]);
    });

    it('hides draft products from results and suggestions', function () {
        Product::factory()->for($this->category)->create(['name_ar' => 'مسودة سرية', 'search_text' => 'مسوده سريه']);

        expect(searchIds('سريه'))->toBe([]);
        $this->getJson('/api/v1/search/suggest?q=سريه')->assertOk()->assertJsonCount(0, 'data');
    });

    it('says a sold out product is coming soon in results and suggestions (REQ22)', function () {
        searchable(['name_ar' => 'سماعة', 'coming_soon' => true], ['is_available' => false]);

        $this->getJson('/api/v1/search?q=سماعة')->assertOk()->assertJsonPath('data.0.coming_soon', true);
        $this->getJson('/api/v1/search/suggest?q=سماعة')->assertOk()->assertJsonPath('data.0.coming_soon', true);
    });
});

describe('requests', function () {
    it('rejects a query shorter than 2 or longer than 100 characters', function (string $query) {
        $this->getJson('/api/v1/search?'.http_build_query(['q' => $query]))
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->getJson('/api/v1/search/suggest?'.http_build_query(['q' => $query]))->assertUnprocessable();
    })->with([
        'one letter' => ['ا'],
        '101 letters' => [str_repeat('a', 101)],
    ]);

    it('suggests 8 products at most', function () {
        foreach (range(1, 10) as $i) {
            searchable(['name_ar' => "كابل {$i}", 'name_en' => null]);
        }

        $this->getJson('/api/v1/search/suggest?q=كابل')->assertOk()->assertJsonCount(8, 'data');
    });

    it('answers from the cache in the same order, without a product hidden since', function () {
        $first = searchable(['name_ar' => 'كابل شحن', 'name_en' => null]);
        $second = searchable(['name_ar' => 'كابل بيانات', 'name_en' => null]);

        $fresh = $this->getJson('/api/v1/search/suggest?q=كابل')->assertOk()->json('data.*.id');
        $cached = $this->getJson('/api/v1/search/suggest?q=كابل')->assertOk()->json('data.*.id');
        expect($cached)->toBe($fresh)->and($fresh)->toHaveCount(2);

        $first->update(['is_visible' => false]);
        $this->getJson('/api/v1/search/suggest?q=كابل')->assertOk()->assertJsonPath('data.*.id', [$second->id]);
    });

    it('limits search to 60 requests a minute', function () {
        foreach (range(1, 60) as $i) {
            $this->getJson('/api/v1/search?q=xx')->assertOk();
        }

        $this->getJson('/api/v1/search?q=xx')
            ->assertStatus(429)
            ->assertJsonPath('code', 'TOO_MANY_REQUESTS')
            ->assertHeader('Retry-After');
    });

    it('filters and counts facets inside the results', function () {
        $anker = Brand::factory()->create();
        $other = Brand::factory()->create();
        $match = searchable(['name_ar' => 'شاحن جداري', 'name_en' => null, 'brand_id' => $anker->id], ['retail_price' => '20.00']);
        searchable(['name_ar' => 'شاحن سيارة', 'name_en' => null, 'brand_id' => $other->id], ['retail_price' => '40.00']);
        searchable(['name_ar' => 'سماعة', 'name_en' => null, 'brand_id' => $other->id]);

        $this->getJson('/api/v1/search?'.http_build_query(['q' => 'شاحن', 'brand' => [$anker->id]]))
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $match->id);

        $facets = $this->getJson('/api/v1/search/facets?'.http_build_query(['q' => 'شاحن', 'brand' => [$anker->id]]))->assertOk()->json('data');
        expect(Arr::pluck($facets['brands'], 'count', 'id'))->toBe([$anker->id => 1, $other->id => 1])
            ->and($facets['price'])->toBe(['min' => '20.00', 'max' => '20.00']);
    });
});

describe('wholesale prices', function () {
    beforeEach(function () {
        searchable(['name_ar' => 'راوتر', 'name_en' => 'Router'], ['retail_price' => '900.00', 'wholesale_price' => '777.77']);
    });

    it('never reaches a guest or a pending trader', function (?Closure $viewer) {
        if ($viewer !== null) {
            $this->withToken($viewer()->createToken('store', ['store'])->plainTextToken);
        }

        foreach (['/api/v1/search?q=router', '/api/v1/search/facets?q=router', '/api/v1/search/suggest?q=router'] as $url) {
            expect($this->getJson($url)->assertOk()->getContent())->not->toContain('777.77')->not->toContain('wholesale');
        }
    })->with([
        'a guest' => [null],
        'a pending trader' => [fn () => User::factory()->trader(TraderStatus::Pending)->create()],
    ]);

    it('prices an approved trader at wholesale, also in suggestions', function () {
        $this->getJson('/api/v1/search/suggest?q=router')->assertJsonPath('data.0.price', '900.00');

        $this->withToken(User::factory()->trader()->create()->createToken('store', ['store'])->plainTextToken);

        $this->getJson('/api/v1/search?q=router')
            ->assertJsonPath('data.0.price', '777.77')
            ->assertJsonPath('data.0.price_type', 'wholesale');
        $this->getJson('/api/v1/search/suggest?q=router')
            ->assertJsonPath('data.0.price', '777.77');
    });
});
