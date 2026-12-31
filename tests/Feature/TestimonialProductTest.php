<?php

use App\Jobs\RevalidateStorefront;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\Testimonial;
use App\Models\User;
use App\Services\Storefront\RevalidateBuffer;
use App\Support\ImageUrls;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $this->withHeader('Accept-Language', '');
    $this->withToken(User::factory()->owner()->create()->createToken('admin', ['admin'])->plainTextToken);
});

/**
 * @return array<string, mixed>|null The product on the home page's only review
 */
function reviewedProduct(string $locale = 'ar'): ?array
{
    return test()->getJson('/api/v1/home', ['Accept-Language' => $locale])->assertOk()->assertJsonCount(1, 'data.testimonials')->json('data.testimonials.0.product');
}

it('saves the city and the product, and shows them in the panel and on the home page', function () {
    $product = Product::factory()->published()->create(['name_ar' => 'شاحن', 'name_en' => 'Charger']);
    $picture = $product->images()->sole();
    $image = ImageUrls::fromBase($picture->path_base, $picture->width, $picture->height);

    $this->postJson(route('admin.testimonials.store'), ['text' => 'شكراً', 'city' => 'حلب', 'product_id' => $product->id])
        ->assertCreated()
        ->assertJsonPath('data.city', 'حلب')
        ->assertJsonPath('data.product_id', $product->id)
        ->assertJsonPath('data.product', ['id' => $product->id, 'name' => 'شاحن', 'image' => $image]);

    $this->getJson(route('admin.testimonials.index'))->assertOk()->assertJsonPath('data.0.product.id', $product->id);
    $this->getJson('/api/v1/home')->assertOk()->assertJsonPath('data.testimonials.0.city', 'حلب');
    // Exactly these keys: no price of any kind.
    expect(reviewedProduct())->toBe(['slug' => $product->slug, 'name' => 'شاحن', 'image' => $image])
        ->and(reviewedProduct('en')['name'])->toBe('Charger');
});

it('still needs a text or a picture beside the city and the product', function () {
    $product = Product::factory()->published()->create();

    $this->postJson(route('admin.testimonials.store'), ['city' => 'حلب', 'product_id' => $product->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('text', 'details');
});

it('takes the city and the product off a review', function () {
    $review = Testimonial::factory()->create(['city' => 'حلب', 'product_id' => Product::factory()->published()->create()->id]);

    $this->patchJson(route('admin.testimonials.update', $review), ['city' => '', 'product_id' => null])
        ->assertOk()
        ->assertJsonPath('data.city', null)
        ->assertJsonPath('data.product_id', null)
        ->assertJsonPath('data.product', null);
});

it('leaves out a product the store does not show, but keeps it in the panel', function (Closure $hide) {
    $product = Product::factory()->published()->create();
    Testimonial::factory()->create(['product_id' => $product->id]);
    $hide($product);

    expect(reviewedProduct())->toBeNull();
    $this->getJson(route('admin.testimonials.index'))->assertOk()->assertJsonPath('data.0.product.id', $product->id);
})->with([
    'hidden' => [fn (Product $product) => $product->update(['is_visible' => false])],
    'not publishable' => [fn (Product $product) => $product->update(['is_publishable' => false])],
    'in a hidden category' => [fn (Product $product) => Category::query()->whereKey($product->category_id)->update(['is_visible' => false])],
]);

it('keeps a product that ran out on its review', function () {
    $product = Product::factory()->published()->create(['is_available' => false]);
    Testimonial::factory()->create(['product_id' => $product->id]);

    expect(reviewedProduct()['slug'])->toBe($product->slug);
});

it('keeps the review of a deleted product, without the product', function () {
    $product = Product::factory()->published()->create();
    $review = Testimonial::factory()->create(['city' => 'حلب', 'product_id' => $product->id]);

    $this->deleteJson(route('admin.products.destroy', $product))->assertNoContent();

    expect($review->fresh())->product_id->toBeNull()->city->toBe('حلب')
        ->and(reviewedProduct())->toBeNull();
});

it('reads the products of the reviews in the same number of queries however many there are', function () {
    $queries = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson('/api/v1/home')->assertOk();

        return count(DB::getQueryLog());
    };
    $review = fn () => Testimonial::factory()->create(['product_id' => Product::factory()->published()->create()->id]);
    $review();
    $queries();
    $one = $queries();

    collect(range(1, 5))->each($review);

    expect($queries())->toBe($one);
});

describe('revalidation', function () {
    beforeEach(function () {
        config(['smartlife.revalidate.url' => 'https://store.test/api/revalidate']);
        // Out of stock, so no list of the home page has it: only the review can bring home in.
        $this->product = Product::factory()->published()->create(['is_available' => false]);
        $this->product->variants()->update(['is_available' => false]);
        $this->second = ProductImage::factory()->for($this->product)->create(['sort' => 1]);
    });

    it('refreshes the home page when the product on a review changes', function (Closure $change) {
        Testimonial::factory()->create(['product_id' => $this->product->id]);
        app(RevalidateBuffer::class)->flush();
        Queue::fake([RevalidateStorefront::class]);

        $change->call($this);

        Queue::assertPushed(RevalidateStorefront::class, fn (RevalidateStorefront $job): bool => in_array('home', $job->tags, true));
    })->with([
        'renamed' => [function () {
            $this->patchJson(route('admin.products.update', $this->product), ['name_ar' => 'اسم جديد'])->assertOk();
        }],
        'hidden' => [function () {
            $this->patchJson(route('admin.products.visibility', $this->product), ['is_visible' => false])->assertOk();
        }],
        'deleted' => [function () {
            $this->deleteJson(route('admin.products.destroy', $this->product))->assertNoContent();
        }],
        'given another main picture' => [function () {
            $first = $this->product->images()->whereKeyNot($this->second->id)->sole();
            $this->putJson(route('admin.products.images.sort', $this->product), ['ids' => [$this->second->id, $first->id]])->assertNoContent();
        }],
    ]);

    it('does not refresh it for a product on no shown review', function () {
        Testimonial::factory()->create(['product_id' => $this->product->id, 'is_active' => false]);
        app(RevalidateBuffer::class)->flush();
        Queue::fake([RevalidateStorefront::class]);

        $this->patchJson(route('admin.products.update', $this->product), ['name_ar' => 'اسم جديد'])->assertOk();

        Queue::assertPushed(RevalidateStorefront::class, fn (RevalidateStorefront $job): bool => ! in_array('home', $job->tags, true));
    });
});
