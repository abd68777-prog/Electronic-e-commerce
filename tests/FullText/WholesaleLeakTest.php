<?php

use App\Enums\TraderStatus;
use App\Models\Brand;
use App\Models\Category;
use App\Models\ExchangeRate;
use App\Models\Page;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\User;
use App\Models\Variant;
use App\Services\ExchangeRateService;
use App\Services\PricingService;
use App\Services\ProductDisplayService;
use App\Services\SettingsService;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Smartlife\Locations\Models\District;
use Smartlife\Locations\Models\Governorate;

/*
| T30: the wholesale price never leaves the server except for an approved trader. A manual
| wholesale price (777.77) and a category-discount one are set, with their SYP equivalents,
| and every store route that shows a price is read as each identity. This lives with the
| FULLTEXT tests so that search finds the products (InnoDB indexes committed rows only).
*/

beforeEach(function () {
    $this->withHeader('Accept-Language', '');
    app(SettingsService::class)->set(SettingsService::PAYMENT_METHODS, ['cod' => true, 'shamcash' => true]);
    ExchangeRate::query()->create(['rate' => '155.25', 'checked_at' => now()]);
    cache()->forget(ExchangeRateService::CACHE_KEY);
    app()->forgetScopedInstances();

    $this->governorate = Governorate::factory()->create();
    $this->district = District::factory()->create(['governorate_id' => $this->governorate->id]);
    Page::factory()->create(['key' => 'about']);

    $parent = Category::factory()->create(['slug' => 'devices']);
    $category = Category::factory()->create(['slug' => 'phones', 'parent_id' => $parent->id, 'wholesale_discount_pct' => 7]);
    $brand = Brand::factory()->create(['slug' => 'samsung']);

    $this->manual = leakProduct(['slug' => 'galaxy', 'name_en' => 'Galaxy phone', 'is_featured' => true, 'wholesale_min_qty' => 3,
        'brand_id' => $brand->id, 'category_id' => $category->id], ['retail_price' => '900.00', 'wholesale_price' => '777.77', 'barcode' => '6291041500213']);
    $this->discounted = leakProduct(['slug' => 'pixel', 'name_en' => 'Pixel phone', 'brand_id' => $brand->id, 'category_id' => $category->id],
        ['retail_price' => '1234.56', 'wholesale_price' => null]);

    $pricing = app(PricingService::class);
    $rates = app(ExchangeRateService::class);
    $manual = $pricing->wholesaleFor($this->manual->variants->first());
    $discounted = $pricing->wholesaleFor($this->discounted->variants->first());

    expect($manual)->toBe('777.77')->and($discounted)->not->toBeNull();

    $this->secrets = [$manual, $discounted, '"'.$rates->toSyp($manual).'"', '"'.$rates->toSyp($discounted).'"'];
});

/**
 * A published product with one image and one variant.
 *
 * @param  array<string, mixed>  $attributes
 * @param  array<string, mixed>  $variant
 */
function leakProduct(array $attributes, array $variant): Product
{
    $product = Product::factory()->create(['is_visible' => true, ...$attributes]);
    ProductImage::factory()->for($product)->create();
    Variant::factory()->for($product)->create($variant);
    app(ProductDisplayService::class)->recompute($product);

    return $product->fresh('variants');
}

/**
 * The body of a successful response; the URL is named when it fails.
 */
function leakOk(TestResponse $response, string $url): string
{
    expect($response->status())->toBe(200, $url.' → '.$response->getContent());

    return $response->getContent();
}

/**
 * Every store response that can carry a price, read with the given store token (or none).
 */
function storeResponses(?string $token): string
{
    app('auth')->forgetGuards();
    test()->flushHeaders()->withHeader('Accept-Language', '');
    if ($token !== null) {
        test()->withToken($token);
    }

    $governorate = test()->governorate->id;
    $lines = [['variant_id' => test()->manual->variants->first()->id, 'qty' => 5], ['variant_id' => test()->discounted->variants->first()->id, 'qty' => 5]];

    $bodies = array_map(fn (string $url) => leakOk(test()->getJson($url), $url), [
        '/api/v1/home',
        '/api/v1/categories',
        '/api/v1/categories/phones',
        '/api/v1/categories/phones/products',
        '/api/v1/categories/phones/facets',
        '/api/v1/categories/devices/products',
        '/api/v1/brands/samsung',
        '/api/v1/brands/samsung/products',
        '/api/v1/brands/samsung/facets',
        '/api/v1/products/galaxy',
        '/api/v1/products/pixel',
        '/api/v1/search?q=phone',
        '/api/v1/search/facets?q=phone',
        '/api/v1/search/suggest?q=phone',
        '/api/v1/barcode/6291041500213',
        '/api/v1/settings/public',
        '/api/v1/sitemap',
        '/api/v1/pages/about',
        '/api/v1/locations/governorates?for=delivery',
        "/api/v1/locations/governorates/{$governorate}/districts",
    ]);
    $bodies[] = test()->postJson('/api/v1/cart/preview', ['items' => $lines])->assertOk()->getContent();

    if ($token === null) {
        return implode("\n", $bodies);
    }

    foreach ($lines as $line) {
        test()->postJson('/api/v1/cart/items', $line)->assertSuccessful();
    }

    foreach (['/api/v1/me', '/api/v1/me/trader', '/api/v1/me/addresses', '/api/v1/cart', '/api/v1/checkout/payment-info', '/api/v1/orders'] as $url) {
        $bodies[] = test()->getJson($url)->getContent();
    }

    $quote = test()->postJson('/api/v1/checkout/quote', ['governorate_id' => $governorate, 'payment_method' => 'cod']);
    $bodies[] = $quote->getContent();

    if ($quote->status() === 200) {
        $order = test()->postJson('/api/v1/orders', [
            'idempotency_key' => (string) Str::uuid(),
            'payment_method' => 'cod',
            'customer_name' => 'سامر',
            'customer_phone' => '0944 123 456',
            'governorate_id' => $governorate,
            'district_id' => test()->district->id,
            'address_line' => 'شارع الجلاء، بناء 4',
            'lat' => 33.5138,
            'lng' => 36.2765,
            'quote_hash' => $quote->json('data.quote_hash'),
        ])->assertCreated();
        $bodies[] = $order->getContent();
        $bodies[] = test()->getJson('/api/v1/orders/'.$order->json('data.number'))->assertOk()->getContent();
        $bodies[] = test()->getJson('/api/v1/orders')->assertOk()->getContent();
    }

    return implode("\n", $bodies);
}

it('never shows a wholesale price to anyone but an approved trader', function (?Closure $viewer) {
    $json = storeResponses($viewer === null ? null : $viewer()->createToken('store', ['store'])->plainTextToken);

    expect($json)->toContain('"900.00"')
        ->not->toContain('"wholesale')
        ->not->toContain('wholesale_min_qty')
        ->not->toContain('wholesale_hint');

    foreach ($this->secrets as $secret) {
        expect($json)->not->toContain($secret);
    }
})->with([
    'a guest' => [null],
    'a customer' => [fn () => User::factory()->customer()->create()],
    'a pending trader' => [fn () => User::factory()->trader(TraderStatus::Pending)->create()],
    'a suspended trader' => [fn () => User::factory()->trader(TraderStatus::Suspended)->create()],
]);

it('shows the wholesale prices to an approved trader', function () {
    $json = storeResponses(User::factory()->trader()->create()->createToken('store', ['store'])->plainTextToken);

    expect($json)->toContain('"wholesale"')->toContain('wholesale_min_qty');

    foreach ($this->secrets as $secret) {
        expect($json)->toContain($secret);
    }
});

it('hides the wholesale prices from staff in the panel', function () {
    $this->withToken(User::factory()->staff()->create()->createToken('admin', ['admin'])->plainTextToken);

    $response = $this->getJson('/api/v1/admin/products/'.$this->manual->id)
        ->assertOk()
        ->assertJsonMissingPath('data.variants.0.wholesale_price')
        ->assertJsonMissingPath('data.variants.0.effective_wholesale_price');

    expect($response->getContent())->not->toContain('777.77')->not->toContain('wholesale_price');
});
