<?php

use App\Enums\OptionDisplay;
use App\Enums\TraderStatus;
use App\Models\Banner;
use App\Models\Brand;
use App\Models\Category;
use App\Models\OptionType;
use App\Models\OptionValue;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\User;
use App\Models\Variant;
use App\Services\ProductDisplayService;
use Illuminate\Support\Arr;

beforeEach(function () {
    $this->withHeader('Accept-Language', '');
    $this->category = Category::factory()->create(['slug' => 'phones', 'name_ar' => 'هواتف', 'name_en' => 'Phones']);
});

/**
 * A published product with one image and the given variants. Each variant is
 * [attributes, list<OptionValue>]; the option types follow the order of the first variant's values.
 *
 * @param  array<string, mixed>  $attributes
 * @param  list<array{0: array<string, mixed>, 1?: list<OptionValue>}>  $variants
 */
function storeProduct(array $attributes = [], array $variants = [[[]]]): Product
{
    $product = Product::factory()->create(['is_visible' => true, 'category_id' => test()->category->id, ...$attributes]);
    ProductImage::factory()->for($product)->create();

    $types = collect($variants[0][1] ?? [])->pluck('option_type_id')->values();
    foreach ($types as $index => $typeId) {
        $product->optionTypes()->attach($typeId, ['position' => $index + 1]);
    }

    foreach ($variants as $sort => $variant) {
        $values = collect($variant[1] ?? []);
        Variant::factory()->for($product)->create([
            'combination_key' => $values->isEmpty() ? 'default' : $values->pluck('id')->sort()->implode('-'),
            'wholesale_price' => null,
            'sort' => $sort,
            ...$variant[0],
        ])->values()->attach($values->pluck('id'));
    }

    app(ProductDisplayService::class)->recompute($product);

    return $product->fresh();
}

function storeAs(User $user): void
{
    test()->withToken($user->createToken('store', ['store'])->plainTextToken);
}

function catalogResponses(): string
{
    return implode("\n", array_map(fn (string $url) => test()->getJson($url)->assertOk()->getContent(), [
        '/api/v1/home',
        '/api/v1/categories/phones/products',
        '/api/v1/categories/phones/facets',
        '/api/v1/products',
        '/api/v1/products/facets',
        '/api/v1/products/galaxy',
    ]));
}

it('lists visible products across categories and filters brand pages by parent slug or child id', function () {
    $brand = Brand::factory()->create(['slug' => 'sample']);
    $child = Category::factory()->create(['parent_id' => $this->category->id, 'slug' => 'android']);
    $other = Category::factory()->create(['slug' => 'other']);
    $phone = storeProduct(['brand_id' => $brand->id, 'category_id' => $child->id], [[['retail_price' => '50.00']]]);
    storeProduct(['brand_id' => $brand->id, 'category_id' => $other->id], [[['retail_price' => '80.00']]]);
    storeProduct(['brand_id' => $brand->id, 'is_visible' => false]);

    $this->getJson('/api/v1/products?sort=price_asc&per_page=1')
        ->assertOk()->assertJsonPath('meta.total', 2)->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.slug', $phone->slug);
    $this->getJson('/api/v1/products/facets')->assertOk()->assertJsonPath('data.brands.0.count', 2);

    foreach (['phones', $child->id] as $category) {
        $this->getJson("/api/v1/brands/sample/products?category={$category}")
            ->assertOk()->assertJsonPath('data.*.slug', [$phone->slug]);
        $facets = $this->getJson("/api/v1/brands/sample/facets?category={$category}")
            ->assertOk()->assertJsonPath('data.price.max', '50.00')->json('data.categories');
        expect(Arr::pluck($facets, 'count', 'slug'))->toEqual(['phones' => 1, 'android' => 1, 'other' => 1]);
    }
});

describe('wholesale prices', function () {
    beforeEach(function () {
        $this->product = storeProduct(['slug' => 'galaxy', 'is_featured' => true, 'wholesale_min_qty' => 5], [
            [['retail_price' => '900.00', 'wholesale_price' => '777.77', 'compare_at_price' => '1000.00']],
        ]);
        Product::factory()->for($this->category)->create(['is_visible' => true]);
    });

    it('never reaches a guest, a customer or a trader who is not approved', function (?Closure $viewer) {
        if ($viewer !== null) {
            storeAs($viewer());
        }

        $json = catalogResponses();

        expect($json)->not->toContain('777.77')
            ->not->toContain('wholesale')
            ->toContain('"compare_at_price":"1000.00"')
            ->toContain('"discount_pct":10');
    })->with([
        'a guest' => [null],
        'a customer' => [fn () => User::factory()->customer()->create()],
        'a pending trader' => [fn () => User::factory()->trader(TraderStatus::Pending)->create()],
        'a suspended trader' => [fn () => User::factory()->trader(TraderStatus::Suspended)->create()],
    ]);

    it('shows an approved trader the wholesale price and minimum, without the compare-at price', function () {
        storeAs(User::factory()->trader()->create());

        $this->getJson('/api/v1/categories/phones/products')
            ->assertOk()
            ->assertJsonPath('data.0.price', '777.77')
            ->assertJsonPath('data.0.price_type', 'wholesale')
            ->assertJsonMissingPath('data.0.compare_at_price');

        $this->getJson('/api/v1/products/galaxy')
            ->assertOk()
            ->assertJsonPath('data.wholesale_min_qty', 5)
            ->assertJsonPath('data.variants.0.price', '777.77')
            ->assertJsonPath('data.variants.0.price_type', 'wholesale')
            ->assertJsonMissingPath('data.variants.0.compare_at_price')
            ->assertJsonMissingPath('data.variants.0.wholesale_min_qty');

        $this->getJson('/api/v1/categories/phones/facets?price_min=700&price_max=800')
            ->assertOk()
            ->assertJsonPath('data.price.min', '777.77');
    });
});

describe('product listings', function () {
    beforeEach(function () {
        $this->apple = Brand::factory()->create(['slug' => 'apple']);
        $this->samsung = Brand::factory()->create(['slug' => 'samsung']);
        $this->color = OptionType::factory()->create(['display' => OptionDisplay::Swatch]);
        $this->storage = OptionType::factory()->create();
        $this->black = OptionValue::factory()->for($this->color)->create(['color_hex' => '#000000']);
        $this->white = OptionValue::factory()->for($this->color)->create(['color_hex' => '#FFFFFF']);
        $this->gb128 = OptionValue::factory()->for($this->storage)->create();
        $this->gb256 = OptionValue::factory()->for($this->storage)->create();
    });

    it('combines brand, option and price filters and sorts by price', function () {
        $cheap = storeProduct(['brand_id' => $this->apple->id], [[['retail_price' => '300.00'], [$this->black, $this->gb128]]]);
        $dear = storeProduct(['brand_id' => $this->samsung->id], [[['retail_price' => '500.00'], [$this->black, $this->gb256]]]);
        storeProduct(['brand_id' => $this->apple->id], [[['retail_price' => '400.00'], [$this->white, $this->gb128]]]);
        storeProduct(['brand_id' => $this->samsung->id], [[['retail_price' => '900.00'], [$this->black, $this->gb128]]]);
        storeProduct(['brand_id' => Brand::factory()->create()->id], [[['retail_price' => '350.00'], [$this->black, $this->gb128]]]);

        $query = http_build_query([
            'brand' => [$this->apple->id, $this->samsung->id],
            'opt' => [$this->color->id => [$this->black->id]],
            'price_max' => 600,
            'sort' => 'price_asc',
        ]);

        $this->getJson("/api/v1/categories/phones/products?{$query}")
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.*.id', [$cheap->id, $dear->id]);

        $this->getJson('/api/v1/categories/phones/products?sort=price_desc')
            ->assertJsonPath('data.0.price', '900.00');
    });

    it('matches option values of two types on the same variant', function () {
        storeProduct([], [
            [['retail_price' => '100.00'], [$this->black, $this->gb256]],
            [['retail_price' => '100.00'], [$this->white, $this->gb128]],
        ]);
        $match = storeProduct([], [[['retail_price' => '100.00'], [$this->black, $this->gb128]]]);

        $query = http_build_query(['opt' => [$this->color->id => [$this->black->id], $this->storage->id => [$this->gb128->id]]]);

        $this->getJson("/api/v1/categories/phones/products?{$query}")
            ->assertJsonPath('data.*.id', [$match->id]);
    });

    it('keeps the other brands listed when a brand is chosen', function () {
        storeProduct(['brand_id' => $this->apple->id], [[['retail_price' => '300.00'], [$this->black, $this->gb128]]]);
        storeProduct(['brand_id' => $this->samsung->id], [[['retail_price' => '500.00'], [$this->white, $this->gb128]]]);

        $query = http_build_query(['brand' => [$this->apple->id]]);
        $facets = $this->getJson("/api/v1/categories/phones/facets?{$query}")->assertOk()->json('data');

        expect(Arr::pluck($facets['brands'], 'count', 'slug'))->toBe(['apple' => 1, 'samsung' => 1])
            ->and($facets['price'])->toBe(['min' => '300.00', 'max' => '300.00']);

        $colors = collect($facets['options'])->firstWhere('type_id', $this->color->id);
        expect($colors['display'])->toBe('swatch')
            ->and(Arr::pluck($colors['values'], 'count', 'id'))->toBe([$this->black->id => 1]);

        $query = http_build_query(['opt' => [$this->color->id => [$this->black->id]]]);
        $colors = collect($this->getJson("/api/v1/categories/phones/facets?{$query}")->json('data.options'))->firstWhere('type_id', $this->color->id);
        expect(Arr::pluck($colors['values'], 'count', 'id'))->toBe([$this->black->id => 1, $this->white->id => 1]);
    });

    it('lists a main category with its children, unavailable products last', function () {
        $child = Category::factory()->create(['parent_id' => $this->category->id]);
        $unavailable = storeProduct([], [[['is_available' => false]]]);
        $inChild = storeProduct(['category_id' => $child->id]);

        $this->getJson('/api/v1/categories/phones/products')
            ->assertJsonPath('data.*.id', [$inChild->id, $unavailable->id])
            ->assertJsonPath('data.1.is_available', false);
    });

    it('cuts per_page to 48', function () {
        storeProduct();

        $this->getJson('/api/v1/categories/phones/products?per_page=100')
            ->assertOk()
            ->assertJsonPath('meta.per_page', 48);
    });

    it('rejects an unknown sort', function () {
        $this->getJson('/api/v1/categories/phones/products?sort=cheapest')
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_FAILED');
    });

    it('lists a brand across categories and 404s a hidden one', function () {
        storeProduct(['brand_id' => $this->apple->id]);
        storeProduct(['brand_id' => $this->apple->id, 'category_id' => Category::factory()->create()->id]);
        Brand::factory()->create(['slug' => 'hidden', 'is_visible' => false]);

        $this->getJson('/api/v1/brands/apple/products')->assertJsonPath('meta.total', 2);
        $this->getJson('/api/v1/brands/apple')->assertOk()->assertJsonPath('data.id', $this->apple->id);
        $this->getJson('/api/v1/brands/hidden')->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');
    });
});

describe('quick add', function () {
    it('gives a card the variant to add straight to the cart only when there is one to choose', function (array $variants, ?int $quickAddIndex) {
        $product = storeProduct([], $variants);
        $expected = $quickAddIndex === null ? null : $product->variants()->orderBy('id')->pluck('id')[$quickAddIndex];

        $this->getJson('/api/v1/categories/phones/products')->assertOk()->assertJsonPath('data.0.quick_add_variant_id', $expected);
        $this->getJson('/api/v1/home')->assertOk()->assertJsonPath('data.latest.0.quick_add_variant_id', $expected);
    })->with([
        'one active variant' => [[[[]]], 0],
        'two active variants' => [[[['combination_key' => 'a']], [['combination_key' => 'b']]], null],
        'an archived and an active variant' => [[[['combination_key' => 'a', 'status' => 'archived']], [['combination_key' => 'b']]], 1],
        'an unpriced and a priced variant' => [[[['combination_key' => 'a', 'retail_price' => null]], [['combination_key' => 'b']]], 1],
        'one unavailable variant' => [[[['is_available' => false]]], null],
    ]);
});

describe('product page', function () {
    it('answers PRODUCT_UNAVAILABLE with the category for a draft, NOT_FOUND for an unknown slug', function () {
        Product::factory()->for($this->category)->create(['slug' => 'draft']);

        $this->getJson('/api/v1/products/draft')
            ->assertNotFound()
            ->assertJsonPath('code', 'PRODUCT_UNAVAILABLE')
            ->assertJsonPath('details.category', ['slug' => 'phones', 'name' => 'هواتف']);

        $this->getJson('/api/v1/products/no-such-thing')
            ->assertNotFound()
            ->assertJsonPath('code', 'NOT_FOUND');
    });

    it('sends active priced variants with labels by position and the option values they use', function () {
        $color = OptionType::factory()->create(['name_ar' => 'اللون']);
        $storage = OptionType::factory()->create(['name_ar' => 'السعة']);
        $black = OptionValue::factory()->for($color)->create(['name_ar' => 'أسود']);
        OptionValue::factory()->for($color)->create(['name_ar' => 'أحمر']);
        $gb128 = OptionValue::factory()->for($storage)->create(['name_ar' => '128GB']);
        $product = storeProduct(['slug' => 'phone'], [
            [['retail_price' => '200.00'], [$black, $gb128]],
            [['retail_price' => null], [$black]],
        ]);

        $this->getJson('/api/v1/products/phone')
            ->assertOk()
            ->assertJsonCount(1, 'data.variants')
            ->assertJsonPath('data.variants.0.label', 'أسود / 128GB')
            ->assertJsonPath('data.variants.0.value_ids', [$black->id, $gb128->id])
            ->assertJsonPath('data.display_variant_id', $product->display_variant_id)
            ->assertJsonPath('data.option_types.0.name', 'اللون')
            ->assertJsonPath('data.option_types.0.values.*.name', ['أسود'])
            ->assertJsonPath('data.category.slug', 'phones');
    });

    it('lists up to 8 similar products without the product itself', function () {
        $product = storeProduct(['slug' => 'main']);
        foreach (range(1, 9) as $i) {
            storeProduct();
        }

        $similar = $this->getJson('/api/v1/products/main')->assertOk()->json('data.similar');

        expect($similar)->toHaveCount(8)
            ->and(Arr::pluck($similar, 'id'))->not->toContain($product->id);
    });

    it('speaks English with an Arabic fallback', function () {
        storeProduct(['slug' => 'en', 'name_en' => 'Phone X', 'description_ar' => '<p>وصف</p>', 'description_en' => null]);

        $this->withHeader('Accept-Language', 'en')
            ->getJson('/api/v1/products/en')
            ->assertJsonPath('data.name', 'Phone X')
            ->assertJsonPath('data.description_html', '<p>وصف</p>')
            ->assertJsonPath('data.category.name', 'Phones');

        $this->category->update(['name_en' => null]);
        $this->withHeader('Accept-Language', 'en')
            ->getJson('/api/v1/categories')
            ->assertJsonPath('data.0.name', 'هواتف');
    });
});

describe('home and categories', function () {
    it('builds the home sections from visible content', function () {
        $featured = storeProduct(['is_featured' => true]);
        $latest = storeProduct();
        storeProduct(['is_featured' => true], [[['is_available' => false]]]);
        Brand::factory()->create(['is_visible' => false]);
        $brand = Brand::factory()->create();
        Banner::factory()->create(['link_type' => 'product', 'link_target' => (string) $featured->id, 'sort' => 1]);
        Banner::factory()->create(['link_type' => 'url', 'link_target' => 'https://example.com', 'sort' => 2]);
        Banner::factory()->create(['is_active' => false]);

        $this->getJson('/api/v1/home')
            ->assertOk()
            ->assertJsonPath('data.featured.*.id', [$featured->id])
            ->assertJsonPath('data.latest.*.id', [$latest->id, $featured->id])
            ->assertJsonPath('data.brands.*.id', [$brand->id])
            ->assertJsonPath('data.categories.*.slug', ['phones'])
            ->assertJsonPath('data.banners.0.link', ['type' => 'product', 'slug' => $featured->slug])
            ->assertJsonPath('data.banners.1.link', ['type' => 'url', 'url' => 'https://example.com'])
            ->assertJsonCount(2, 'data.banners');
    });

    it('serves the visible tree and 404s a hidden category', function () {
        $android = Category::factory()->create(['parent_id' => $this->category->id, 'slug' => 'android']);
        $hidden = Category::factory()->create(['parent_id' => $this->category->id, 'is_visible' => false]);
        $secret = Category::factory()->create(['slug' => 'secret', 'is_visible' => false]);
        foreach ([$android, $hidden, $secret] as $category) {
            storeProduct(['category_id' => $category->id]);
        }

        $this->getJson('/api/v1/categories')
            ->assertJsonPath('data.*.slug', ['phones'])
            ->assertJsonPath('data.0.children.*.slug', ['android']);

        $this->getJson('/api/v1/categories/android')
            ->assertOk()
            ->assertJsonPath('data.parent.slug', 'phones')
            ->assertJsonPath('data.breadcrumb.*.slug', ['phones', 'android']);

        $this->getJson('/api/v1/categories/secret')->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');
        $this->category->update(['is_visible' => false]);
        $this->getJson('/api/v1/categories/android')->assertNotFound();
    });

    it('leaves out a category with nothing to buy and brings it back when stock returns (REQ14)', function () {
        $phones = $this->category;
        $laptops = Category::factory()->create(['slug' => 'laptops', 'sort' => 2]);
        $gaming = Category::factory()->create(['parent_id' => $laptops->id, 'slug' => 'gaming']);
        Category::factory()->create(['parent_id' => $laptops->id, 'slug' => 'empty-child']);
        $tablets = Category::factory()->create(['slug' => 'tablets', 'sort' => 3]);
        Category::factory()->create(['slug' => 'nothing', 'sort' => 4]);

        $phone = storeProduct(['category_id' => $phones->id], [[['is_available' => false]]]);
        storeProduct(['category_id' => $gaming->id]);
        storeProduct(['category_id' => $tablets->id, 'is_visible' => false]);

        $this->getJson('/api/v1/categories')
            ->assertJsonPath('data.*.slug', ['laptops'])
            ->assertJsonPath('data.0.children.*.slug', ['gaming']);
        $this->getJson('/api/v1/home')->assertJsonPath('data.categories.*.slug', ['laptops']);

        // Stock returns: the category comes back by itself.
        $phone->variants()->update(['is_available' => true]);
        app(ProductDisplayService::class)->recompute($phone->fresh());

        $this->getJson('/api/v1/categories')->assertJsonPath('data.*.slug', ['phones', 'laptops']);
        $this->getJson('/api/v1/home')->assertJsonPath('data.categories.*.slug', ['phones', 'laptops']);

        // An empty category's own page still opens, so an old link is not a 404.
        $this->getJson('/api/v1/categories/nothing')->assertOk();
    });
});
