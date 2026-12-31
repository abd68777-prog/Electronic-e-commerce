<?php

use App\Jobs\RevalidateStorefront;
use App\Models\AuditLog;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Services\ProductDisplayService;
use App\Services\Storefront\CatalogPageService;
use App\Services\Storefront\RevalidateBuffer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $this->withHeader('Accept-Language', '');
});

function offersPanel(): void
{
    test()->withToken(User::factory()->staff()->create()->createToken('admin', ['admin'])->plainTextToken);
}

describe('offers', function () {
    it('marks a product as an offer, audits it and copies the mark', function () {
        offersPanel();
        $product = Product::factory()->published()->create();

        $this->patchJson(route('admin.products.update', $product), ['is_offer' => true])->assertOk()->assertJsonPath('data.is_offer', true);

        $this->getJson(route('admin.products.index'))->assertOk()->assertJsonPath('data.0.is_offer', true);
        $this->postJson(route('admin.products.duplicate', $product))->assertCreated()->assertJsonPath('data.is_offer', true);
        expect(AuditLog::query()->where('action', 'product.updated')->sole()->after)->toBe(['is_offer' => true]);
    });

    it('is off for a new product unless sent', function () {
        offersPanel();

        $this->postJson(route('admin.products.store'), ['category_id' => Category::factory()->create()->id, 'name_ar' => 'منتج'])
            ->assertCreated()
            ->assertJsonPath('data.is_offer', false);
    });

    it('shows the newest 12 available offers on the home page', function () {
        $offers = Product::factory()->count(13)->published()->create(['is_offer' => true]);
        Product::factory()->published()->create();
        foreach (['is_visible', 'is_publishable', 'is_available'] as $missing) {
            Product::factory()->published()->create(['is_offer' => true, $missing => false]);
        }

        $ids = $this->getJson('/api/v1/home')->assertOk()->json('data.offers.*.id');

        expect($ids)->toBe($offers->pluck('id')->reverse()->take(12)->values()->all());
    });

    it('is an empty list without offers', function () {
        $this->getJson('/api/v1/home')->assertOk()->assertJsonPath('data.offers', [])->assertJsonPath('data.category_sections', []);
    });

    it('filters the products and their facets with offers=1, together with the other filters', function () {
        [$samsung, $apple] = Brand::factory()->count(2)->create();
        $offer = Product::factory()->published()->create(['is_offer' => true, 'brand_id' => $samsung->id]);
        Product::factory()->published()->create(['is_offer' => true, 'brand_id' => $apple->id]);
        Product::factory()->published()->create(['brand_id' => $samsung->id]);

        $this->getJson("/api/v1/products?offers=1&brand[]={$samsung->id}")->assertOk()->assertJsonPath('data.*.id', [$offer->id]);
        // The brand facet drops its own filter, never the offers one.
        $this->getJson("/api/v1/products/facets?offers=1&brand[]={$samsung->id}")
            ->assertOk()
            ->assertJsonPath('data.brands.*.count', [1, 1]);
        $this->getJson('/api/v1/products?offers=0')->assertOk()->assertJsonPath('meta.total', 3);
    });

    it('is not a filter of the category lists', function () {
        $product = Product::factory()->published()->create();

        $this->getJson("/api/v1/categories/{$product->category->slug}/products?offers=1")->assertOk()->assertJsonPath('meta.total', 1);
    });
});

describe('category sections', function () {
    it('lists up to 6 newest products of each category and its children, in the order of the categories', function () {
        $watches = Category::factory()->create(['sort' => 2, 'name_ar' => 'ساعات']);
        $phones = Category::factory()->create(['sort' => 1, 'name_ar' => 'هواتف']);
        $android = Category::factory()->create(['parent_id' => $phones->id]);
        $hidden = Category::factory()->create(['parent_id' => $phones->id, 'is_visible' => false]);
        $empty = Category::factory()->create(['sort' => 0]);
        Product::factory()->published()->create(['category_id' => $empty->id, 'is_available' => false]);
        Product::factory()->published()->create(['category_id' => $hidden->id]);
        $watch = Product::factory()->published()->create(['category_id' => $watches->id]);
        $androids = Product::factory()->count(7)->published()
            ->sequence(fn ($sequence) => ['published_at' => now()->subDays($sequence->index)])
            ->create(['category_id' => $android->id]);

        $sections = $this->getJson('/api/v1/home')->assertOk()->json('data.category_sections');

        expect($sections)->toHaveCount(2)
            ->and($sections[0]['category'])->toBe(['id' => $phones->id, 'slug' => $phones->slug, 'name' => 'هواتف', 'image' => null, 'icon' => null])
            ->and(array_column($sections[0]['products'], 'id'))->toBe($androids->take(6)->pluck('id')->all())
            ->and($sections[1]['category']['id'])->toBe($watches->id)
            ->and(array_column($sections[1]['products'], 'id'))->toBe([$watch->id]);
    });

    it('reads the sections in the same number of queries however many there are', function () {
        $queries = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson('/api/v1/home')->assertOk();

            return count(DB::getQueryLog());
        };
        Product::factory()->count(2)->published()->create();
        $queries();
        $two = $queries();

        Product::factory()->count(6)->published()->create();

        expect($queries())->toBe($two);
    });

    it('prices the offers and the sections by the viewer', function () {
        $product = Product::factory()->published()->create(['is_offer' => true]);
        $product->variants()->update(['retail_price' => '900.00', 'wholesale_price' => '777.77']);
        app(ProductDisplayService::class)->recompute($product);

        expect($this->getJson('/api/v1/home')->assertOk()->getContent())->not->toContain('777.77')->not->toContain('wholesale');

        $this->withToken(User::factory()->trader()->create()->createToken('store', ['store'])->plainTextToken);
        $this->getJson('/api/v1/home')
            ->assertJsonPath('data.offers.0.price', '777.77')
            ->assertJsonPath('data.category_sections.0.products.0.price', '777.77');
    });
});

describe('revalidation', function () {
    beforeEach(function () {
        config(['smartlife.revalidate.url' => 'https://store.test/api/revalidate']);
    });

    it('refreshes the home page when a product becomes an offer', function () {
        Queue::fake([RevalidateStorefront::class]);
        offersPanel();

        $this->patchJson(route('admin.products.update', Product::factory()->create()), ['is_offer' => true])->assertOk();

        Queue::assertPushed(RevalidateStorefront::class, fn (RevalidateStorefront $job) => in_array('home', $job->tags, true));
    });

    it('counts the offers and the section products as home products', function () {
        // Older than the 12 latest, so only its own mark or section brings it in.
        $offer = Product::factory()->published()->create(['is_offer' => true, 'published_at' => now()->subYear()]);
        $inSection = Product::factory()->published()->create(['published_at' => now()->subYear()]);
        $crowded = Category::factory()->create();
        $elsewhere = Product::factory()->published()->create(['published_at' => now()->subYear(), 'category_id' => $crowded->id]);
        Product::factory()->count(12)->published()->create(['category_id' => $crowded->id]);

        expect(app(CatalogPageService::class)->homeProductIds())
            ->toContain($offer->id, $inSection->id)
            ->not->toContain($elsewhere->id);

        app(RevalidateBuffer::class)->product($inSection->fresh());
        expect(app(RevalidateBuffer::class)->pending())->toContain('home');
    });
});
