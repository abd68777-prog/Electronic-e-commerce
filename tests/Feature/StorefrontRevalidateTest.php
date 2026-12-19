<?php

use App\Jobs\RecomputeCategoryProducts;
use App\Jobs\RevalidateStorefront;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\User;
use App\Models\Variant;
use App\Services\ProductDisplayService;
use App\Services\Storefront\ContentService;
use App\Services\Storefront\RevalidateBuffer;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    config(['smartlife.revalidate.url' => 'https://store.test/api/revalidate', 'smartlife.revalidate.secret' => 'shh']);
    Queue::fake([RevalidateStorefront::class]);
});

/**
 * Signs in to the panel as the owner.
 */
function revalidateAsOwner(): void
{
    test()->withToken(User::factory()->owner()->create()->createToken('admin', ['admin'])->plainTextToken);
}

/**
 * The tags of the only RevalidateStorefront job pushed, sorted.
 *
 * @return list<string>
 */
function revalidatedTags(): array
{
    Queue::assertPushed(RevalidateStorefront::class, 1);
    $tags = Queue::pushed(RevalidateStorefront::class)->first()->tags;
    sort($tags);

    return $tags;
}

it('revalidates the product, its category and parent, and its brand in one job after a price change, not home for a hidden product', function () {
    revalidateAsOwner();
    $parent = Category::factory()->create();
    $category = Category::factory()->create(['parent_id' => $parent->id]);
    $brand = Brand::factory()->create();
    $product = Product::factory()->create(['category_id' => $category->id, 'brand_id' => $brand->id]);
    $variant = Variant::factory()->for($product)->create(['retail_price' => '100.00']);

    $this->putJson(route('admin.products.variants', $product), ['variants' => [
        ['id' => $variant->id, 'retail_price' => '120.00'],
    ]])->assertOk();

    expect(revalidatedTags())->toEqualCanonicalizing(["brand:{$brand->id}", "category:{$category->id}", "category:{$parent->id}", "product:{$product->id}"]);
});

it('adds the home page when a product is shown or hidden', function () {
    revalidateAsOwner();
    $product = Product::factory()->create();
    ProductImage::factory()->for($product)->create();
    Variant::factory()->for($product)->create();

    $this->patchJson(route('admin.products.visibility', $product), ['is_visible' => true])->assertOk();

    expect(revalidatedTags())->toContain('home', "product:{$product->id}", "category:{$product->category_id}");
});

it('adds the home page when a visible product moves to another category (REQ14)', function () {
    revalidateAsOwner();
    $from = Category::factory()->create();
    $to = Category::factory()->create();
    $product = Product::factory()->create(['category_id' => $from->id, 'is_visible' => true]);
    Variant::factory()->for($product)->create();
    // Derived columns settled first, so only the move can bring home in.
    app(ProductDisplayService::class)->recompute($product);
    app(RevalidateBuffer::class)->flush();
    Queue::fake([RevalidateStorefront::class]);

    $this->patchJson(route('admin.products.update', $product), ['category_id' => $to->id])->assertOk();

    expect(revalidatedTags())->toContain('home', "category:{$from->id}", "category:{$to->id}");
});

it('revalidates the home page for banners, the page for its key, and settings', function (Closure $request, string $tag) {
    revalidateAsOwner();

    $request();

    expect(revalidatedTags())->toContain($tag);
})->with([
    'a page' => [fn () => test()->putJson(route('admin.pages.update', 'about'), ['title_ar' => 'من نحن', 'content_ar' => '<p>نص</p>'])->assertOk(), 'page:about'],
    'payment settings' => [fn () => test()->putJson(route('admin.settings.payments.update'), ['cod' => true, 'shamcash' => false])->assertOk(), 'settings'],
]);

it('sends nothing for a change that rolls back', function () {
    $product = Product::factory()->create();

    try {
        DB::transaction(function () use ($product): void {
            app(RevalidateBuffer::class)->product($product);

            throw new RuntimeException('rolled back');
        });
    } catch (RuntimeException) {
    }

    app(RevalidateBuffer::class)->flush();

    Queue::assertNothingPushed();
});

it('merges repeated tags into one job and forgets the cached sitemap', function () {
    Cache::put(ContentService::SITEMAP_CACHE_KEY, ['stale'], 3600);
    $buffer = app(RevalidateBuffer::class);

    $buffer->add('home', 'product:1');
    $buffer->add('home', 'product:1', 'brand:2');
    $buffer->flush();
    $buffer->flush();

    expect(revalidatedTags())->toBe(['brand:2', 'home', 'product:1'])
        ->and(Cache::has(ContentService::SITEMAP_CACHE_KEY))->toBeFalse();
});

it('dispatches nothing without a storefront url', function () {
    config(['smartlife.revalidate.url' => null]);
    $buffer = app(RevalidateBuffer::class);

    $buffer->add('home');
    $buffer->flush();

    Queue::assertNothingPushed();
});

it('posts the tags with the secret header to the storefront', function () {
    Http::fake(['store.test/*' => Http::response(['revalidated' => true])]);

    (new RevalidateStorefront(['home', 'product:1']))->handle();

    Http::assertSent(fn (Request $request) => $request->url() === 'https://store.test/api/revalidate'
        && $request->method() === 'POST'
        && $request->header('X-Revalidate-Secret') === ['shh']
        && $request->data() === ['tags' => ['home', 'product:1']]);
});

it('fails on a storefront error so the queue retries it with backoff', function () {
    Http::fake(['store.test/*' => Http::response('down', 500)]);
    $job = new RevalidateStorefront(['home']);

    expect(fn () => $job->handle())->toThrow(RequestException::class)
        ->and($job->tries)->toBe(5)
        ->and($job->backoff())->toBe([10, 30, 60, 120]);
});

it('recomputes every product of a large category after its wholesale discount changes', function () {
    $category = Category::factory()->create(['wholesale_discount_pct' => null]);
    $child = Category::factory()->create(['parent_id' => $category->id]);
    $products = Product::factory()->count(450)->sequence(fn ($sequence) => ['category_id' => $sequence->index % 3 === 0 ? $child->id : $category->id])->create();
    Variant::factory()->count(450)->sequence(fn ($sequence) => ['product_id' => $products[$sequence->index]->id])->create(['retail_price' => '100.00', 'wholesale_price' => null]);
    $category->update(['wholesale_discount_pct' => '10.00']);

    (new RecomputeCategoryProducts($category->id))->handle(app(ProductDisplayService::class));

    expect(Product::query()->where('display_wholesale_price', '90.00')->count())->toBe(450)
        ->and(app(RevalidateBuffer::class)->pending())->toContain("product:{$products->last()->id}", "category:{$category->id}", "category:{$child->id}");
});

it('queues one category recompute at a time', function () {
    Queue::fake([RecomputeCategoryProducts::class]);
    $category = Category::factory()->create();

    RecomputeCategoryProducts::dispatch($category->id);
    RecomputeCategoryProducts::dispatch($category->id);
    RecomputeCategoryProducts::dispatch($category->id, false);

    Queue::assertPushed(RecomputeCategoryProducts::class, 2);
});
