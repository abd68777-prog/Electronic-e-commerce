<?php

use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use App\Services\ProductDisplayService;
use App\Services\Storefront\BestSellers;
use App\Services\Storefront\CatalogPageService;

beforeEach(function () {
    $this->withHeader('Accept-Language', '');
    $this->travelTo('2026-12-30 12:00:00');
});

/**
 * An order of $qty pieces of the product.
 *
 * @param  array<string, mixed>  $order
 */
function sold(Product $product, int $qty, array $order = []): void
{
    OrderItem::factory()
        ->for(Order::factory()->create(['status' => OrderStatus::Delivered, ...$order]))
        ->create(['product_id' => $product->id, 'qty' => $qty]);
}

it('ranks by the quantity sold in confirmed orders of the last 90 days, then the newest product', function () {
    [$a, $b, $c, $d, $unsold] = Product::factory()->count(5)->published()->create();
    sold($a, 2);
    sold($a, 2, ['status' => OrderStatus::Confirmed, 'type' => OrderType::Wholesale]);
    sold($b, 9);
    sold($c, 4, ['submitted_at' => '2026-10-01 12:00:00']);
    sold($d, 1);
    sold($d, 50, ['status' => OrderStatus::Cancelled]);
    sold($d, 50, ['status' => OrderStatus::PendingConfirmation]);
    sold($d, 50, ['submitted_at' => '2026-10-01 11:59:59']);

    $response = $this->getJson('/api/v1/home')->assertOk();

    expect($response->json('data.best_sellers.*.id'))->toBe([$b->id, $c->id, $a->id, $d->id])
        ->and($response->json('data.best_sellers.0'))->toHaveKeys(['id', 'price'])->not->toHaveKeys(['qty', 'sold']);
});

it('shows none on the home page while fewer than 4 can be bought', function () {
    $products = Product::factory()->count(4)->published()->create();
    $products->each(fn (Product $product) => sold($product, 1));
    $products[0]->update(['is_available' => false]);

    $this->getJson('/api/v1/home')->assertOk()->assertJsonPath('data.best_sellers', []);
    $this->getJson('/api/v1/products?best_sellers=1')->assertOk()->assertJsonPath('meta.total', 4);

    $products[0]->update(['is_available' => true]);
    $this->getJson('/api/v1/home')->assertJsonCount(4, 'data.best_sellers');
});

it('shows 12 at most, and counts them as home products', function () {
    // Older than the 12 latest and crowded out of its section: only its sales bring it in.
    $category = Product::factory()->published()->create()->category;
    $sellers = Product::factory()->count(13)->published()->create(['published_at' => now()->subYear(), 'category_id' => $category->id]);
    Product::factory()->count(12)->published()->create(['category_id' => $category->id]);
    $sellers->each(fn (Product $product, int $index) => sold($product, 20 - $index));

    expect($this->getJson('/api/v1/home')->json('data.best_sellers.*.id'))->toBe($sellers->take(12)->pluck('id')->all())
        ->and(app(CatalogPageService::class)->homeProductIds())->toContain($sellers[0]->id)->not->toContain($sellers[12]->id);
});

it('lists the products sold with best_sellers=1, in their order unless a sort is sent', function () {
    [$few, $many, $unsold] = Product::factory()->count(3)->published()->create();
    sold($few, 1);
    sold($many, 5);
    $few->update(['display_retail_price' => '10.00']);
    $many->update(['display_retail_price' => '20.00']);

    $this->getJson('/api/v1/products?best_sellers=1')->assertOk()->assertJsonPath('data.*.id', [$many->id, $few->id]);
    $this->getJson('/api/v1/products?best_sellers=1&sort=price_asc')->assertJsonPath('data.*.id', [$few->id, $many->id]);
    $this->getJson('/api/v1/products?best_sellers=1&price_max=15')->assertJsonPath('data.*.id', [$few->id]);
    $this->getJson('/api/v1/products/facets?best_sellers=1&price_max=15')->assertOk()->assertJsonPath('data.price', ['min' => '10.00', 'max' => '20.00']);
    $this->getJson('/api/v1/products?sort=best_sellers')->assertUnprocessable();
});

it('is empty before the first sale', function () {
    Product::factory()->published()->create();

    $this->getJson('/api/v1/products?best_sellers=1')->assertOk()->assertJsonPath('data', []);
});

it('keeps the ranking for an hour', function () {
    [$first, $second] = Product::factory()->count(2)->published()->create();
    sold($first, 1);
    $this->getJson('/api/v1/products?best_sellers=1')->assertJsonPath('data.*.id', [$first->id]);

    sold($second, 5);
    $this->getJson('/api/v1/products?best_sellers=1')->assertJsonPath('data.*.id', [$first->id]);

    $this->travel(61)->minutes();
    $this->getJson('/api/v1/products?best_sellers=1')->assertJsonPath('data.*.id', [$second->id, $first->id]);
});

it('prices them by the viewer', function () {
    $products = Product::factory()->count(4)->published()->create();
    $products->each(function (Product $product): void {
        $product->variants()->update(['retail_price' => '900.00', 'wholesale_price' => '777.77']);
        app(ProductDisplayService::class)->recompute($product);
    });
    // Recomputing reads the ranking (home products), which would cache it before the sales.
    cache()->forget(BestSellers::CACHE_KEY);
    $products->each(fn (Product $product) => sold($product, 1));

    expect($this->getJson('/api/v1/home')->assertJsonCount(4, 'data.best_sellers')->getContent())->not->toContain('777.77')->not->toContain('wholesale');

    $this->withToken(User::factory()->trader()->create()->createToken('store', ['store'])->plainTextToken);
    $this->getJson('/api/v1/home')->assertJsonPath('data.best_sellers.0.price', '777.77');
});
