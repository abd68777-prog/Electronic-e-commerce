<?php

use App\Enums\VariantStatus;
use App\Models\AuditLog;
use App\Models\Category;
use App\Models\OptionValue;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\User;
use App\Models\Variant;
use App\Services\ProductDisplayService;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $this->withHeader('Accept-Language', '');
});

function adminAs(string $type): void
{
    test()->withToken(User::factory()->{$type}()->create()->createToken('admin', ['admin'])->plainTextToken);
}

describe('create and edit', function () {
    it('creates a hidden product with one unpriced default variant', function () {
        adminAs('staff');
        $category = Category::factory()->create();

        $response = $this->postJson(route('admin.products.store'), [
            'category_id' => $category->id, 'name_ar' => 'آيفون 15', 'name_en' => 'iPhone 15',
            'description_ar' => '<p>وصف <script>alert(1)</script></p>',
        ])->assertCreated()
            ->assertJsonPath('data.slug', 'iphone-15')
            ->assertJsonPath('data.is_visible', false)
            ->assertJsonPath('data.is_publishable', false)
            ->assertJsonPath('data.has_orders', false)
            ->assertJsonPath('data.missing_requirements', ['image', 'priced_variant'])
            ->assertJsonPath('data.variants.0.combination_key', 'default')
            ->assertJsonPath('data.variants.0.label_ar', 'الافتراضي')
            ->assertJsonPath('data.variants.0.retail_price', null)
            ->assertJsonPath('data.category.id', $category->id);

        expect($response->json('data.description_ar'))->not->toContain('<script>');
    });

    it('rejects a main category that has subcategories', function () {
        adminAs('staff');
        $main = Category::factory()->create();
        Category::factory()->create(['parent_id' => $main->id]);

        $this->postJson(route('admin.products.store'), ['category_id' => $main->id, 'name_ar' => 'منتج'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['category_id'], 'details');
    });

    it('forbids staff to send a wholesale field and hides them from staff', function () {
        adminAs('staff');
        $product = Product::factory()->published()->create();

        $this->patchJson(route('admin.products.update', $product), ['wholesale_excluded' => true])
            ->assertForbidden()
            ->assertJsonPath('code', 'FORBIDDEN');

        $this->getJson(route('admin.products.show', $product))
            ->assertOk()
            ->assertJsonMissingPath('data.wholesale_excluded')
            ->assertJsonMissingPath('data.wholesale_min_qty')
            ->assertJsonMissingPath('data.variants.0.wholesale_price')
            ->assertJsonMissingPath('data.variants.0.effective_wholesale_price');
    });

    it('lets the owner edit and see the wholesale fields', function () {
        adminAs('owner');
        $product = Product::factory()->published()->create();

        $this->patchJson(route('admin.products.update', $product), ['wholesale_min_qty' => 5, 'name_ar' => 'اسم جديد'])
            ->assertOk()
            ->assertJsonPath('data.wholesale_min_qty', 5)
            ->assertJsonPath('data.wholesale_excluded', false)
            ->assertJsonPath('data.name_ar', 'اسم جديد')
            ->assertJsonPath('data.variants.0.wholesale_price', '90.00')
            ->assertJsonPath('data.variants.0.effective_wholesale_price', '90.00');

        expect($product->fresh()->search_text)->toContain('اسم جديد');
    });

    it('keeps a visible but incomplete product out of the store and says why', function () {
        adminAs('staff');
        $product = Product::factory()->create(['search_text' => '']);
        Variant::factory()->for($product)->create(['retail_price' => '100.00']);

        $this->patchJson(route('admin.products.visibility', $product), ['is_visible' => true])
            ->assertOk()
            ->assertJsonPath('data.is_visible', true)
            ->assertJsonPath('data.is_publishable', false)
            ->assertJsonPath('data.missing_requirements', ['image'])
            ->assertJsonPath('data.published_at', null);

        expect(Product::visibleInStore()->count())->toBe(0);
    });
});

describe('delete', function () {
    it('refuses to delete a product that is in an order', function () {
        adminAs('owner');
        $product = Product::factory()->published()->create();
        OrderItem::factory()->create(['product_id' => $product->id, 'variant_id' => $product->variants()->value('id')]);

        $this->deleteJson(route('admin.products.destroy', $product))
            ->assertConflict()
            ->assertJsonPath('code', 'IN_USE');

        expect($product->fresh())->not->toBeNull();
    });

    it('deletes a product with its variants, images and image files', function () {
        Storage::fake('public');
        adminAs('owner');
        $product = Product::factory()->published()->create();
        $pathBase = $product->images()->value('path_base');
        Storage::disk('public')->put("{$pathBase}-md.webp", 'x');

        $this->deleteJson(route('admin.products.destroy', $product))->assertNoContent();

        expect(Product::count())->toBe(0)
            ->and(Variant::count())->toBe(0)
            ->and(ProductImage::count())->toBe(0);
        Storage::disk('public')->assertMissing("{$pathBase}-md.webp");
    });
});

it('duplicates a product hidden, with the same variants and images and a new slug', function () {
    Storage::fake('public');
    adminAs('staff');
    $source = Product::factory()->published()->create(['name_ar' => 'كاميرا', 'name_en' => 'Camera', 'slug' => 'camera']);
    $value = OptionValue::factory()->create();
    $source->optionTypes()->attach($value->option_type_id, ['position' => 1]);
    $source->variants()->first()->values()->attach($value);
    $pathBase = $source->images()->value('path_base');
    Storage::disk('public')->put("{$pathBase}-lg.webp", 'image');
    Product::factory()->create(['slug' => 'camera-copy']);

    $response = $this->postJson(route('admin.products.duplicate', $source))
        ->assertCreated()
        ->assertJsonPath('data.name_ar', 'كاميرا (نسخة)')
        ->assertJsonPath('data.name_en', 'Camera (copy)')
        ->assertJsonPath('data.slug', 'camera-copy-2')
        ->assertJsonPath('data.is_visible', false)
        ->assertJsonPath('data.is_publishable', true)
        ->assertJsonPath('data.option_types.0.value_ids', [$value->id])
        ->assertJsonPath('data.variants.0.retail_price', '100.00')
        ->assertJsonCount(1, 'data.images');

    $copy = Product::find($response->json('data.id'));
    $copyImage = $copy->images()->value('path_base');

    expect($copyImage)->toStartWith("products/{$copy->id}/")
        ->and($copy->published_at)->toBeNull();
    Storage::disk('public')->assertExists("{$copyImage}-lg.webp");
    Storage::disk('public')->assertExists("{$pathBase}-lg.webp");
});

describe('list', function () {
    it('lists the newest first with the list item fields', function () {
        adminAs('staff');
        $older = Product::factory()->published()->create();
        $newer = Product::factory()->create();
        Variant::factory()->for($newer)->create();

        $this->getJson(route('admin.products.index'))
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.per_page', 25)
            ->assertJsonPath('data.0.id', $newer->id)
            ->assertJsonPath('data.0.missing_requirements', ['image'])
            ->assertJsonPath('data.0.image', null)
            ->assertJsonPath('data.1.id', $older->id)
            ->assertJsonPath('data.1.display_retail_price', '100.00')
            ->assertJsonPath('data.1.single_variant_id', $older->variants()->value('id'))
            ->assertJsonPath('data.1.missing_requirements', [])
            ->assertJsonStructure(['data' => [['category' => ['id', 'name_ar']]]])
            ->assertJsonPath('data.1.image.md', Storage::disk('public')->url($older->images()->value('path_base').'-md.webp'));
    });

    it('filters products that have an active variant without a retail price', function () {
        adminAs('staff');
        Product::factory()->published()->create();
        $pending = Product::factory()->published()->create();
        Variant::factory()->for($pending)->create(['combination_key' => 'x', 'retail_price' => null]);
        $archived = Product::factory()->published()->create();
        Variant::factory()->for($archived)->create(['combination_key' => 'x', 'retail_price' => null, 'status' => VariantStatus::Archived]);

        $this->getJson(route('admin.products.index', ['pending_pricing' => 1]))
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $pending->id)
            ->assertJsonPath('data.0.single_variant_id', null);
    });

    it('filters incomplete products and searches the normalized names and model', function () {
        adminAs('staff');
        $product = Product::factory()->published()->create(['name_ar' => 'إطلالة', 'model_number' => 'DS-2CD1043']);
        app(ProductDisplayService::class)->recompute($product);
        $incomplete = Product::factory()->create();

        $this->getJson(route('admin.products.index', ['incomplete' => 1]))->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $incomplete->id);
        $this->getJson(route('admin.products.index', ['q' => 'اطلاله']))->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $product->id);
        $this->getJson(route('admin.products.index', ['q' => 'ds-2cd']))->assertJsonPath('meta.total', 1);
    });

    it('shows the wholesale price applied to the display variant to the owner only', function (string $viewer, bool $sees) {
        adminAs($viewer);
        $product = Product::factory()->published()->create();
        $product->variants()->update(['retail_price' => '100.00', 'wholesale_price' => '80.00']);
        app(ProductDisplayService::class)->recompute($product);

        $row = $this->getJson(route('admin.products.index'))->assertOk()->json('data.0');

        expect($row['display_retail_price'])->toBe('100.00');
        $sees
            ? expect($row['display_wholesale_price'])->toBe('80.00')
            : expect($row)->not->toHaveKey('display_wholesale_price');
    })->with([
        'owner' => ['owner', true],
        'staff' => ['staff', false],
    ]);

    it('gives the stock of the tracked active variants, or null when none is tracked', function () {
        adminAs('staff');
        $tracked = Product::factory()->create();
        Variant::factory()->for($tracked)->create(['combination_key' => 'a', 'stock_qty' => 3]);
        Variant::factory()->for($tracked)->create(['combination_key' => 'b', 'stock_qty' => 4]);
        Variant::factory()->for($tracked)->create(['combination_key' => 'c', 'stock_qty' => 50, 'status' => VariantStatus::Archived]);
        $untracked = Product::factory()->create();
        Variant::factory()->for($untracked)->create(['combination_key' => 'x', 'stock_qty' => null]);

        $rows = collect($this->getJson(route('admin.products.index'))->json('data'))->keyBy('id');

        expect($rows[$tracked->id]['stock_qty'])->toBe(7)
            ->and($rows[$untracked->id]['stock_qty'])->toBeNull();
    });

    it('covers the subcategories when filtering by a main category', function () {
        adminAs('staff');
        $main = Category::factory()->create();
        $child = Category::factory()->create(['parent_id' => $main->id]);
        Product::factory()->for($child)->create();
        Product::factory()->create();

        $this->getJson(route('admin.products.index', ['category_id' => $main->id]))
            ->assertJsonPath('meta.total', 1)->assertJsonPath('meta.counts.all', 1);
        $this->getJson(route('admin.products.index', ['category_id' => $child->id]))->assertJsonPath('meta.total', 1);
    });

    it('counts each tab for the same search and filters, the tab filters aside', function () {
        adminAs('staff');
        $category = Category::factory()->create();
        Product::factory()->published()->for($category)->create();
        $pending = Product::factory()->published()->for($category)->create();
        Variant::factory()->for($pending)->create(['combination_key' => 'x', 'retail_price' => null]);
        Product::factory()->for($category)->create();
        $archived = Product::factory()->for($category)->create();
        Variant::factory()->for($archived)->create(['combination_key' => 'x', 'retail_price' => null, 'status' => VariantStatus::Archived]);
        Product::factory()->published()->create();

        $this->getJson(route('admin.products.index', ['category_id' => $category->id, 'is_visible' => 1]))
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.counts', ['all' => 4, 'visible' => 2, 'hidden' => 2, 'pending_pricing' => 1, 'incomplete' => 2]);
    });
});

it('requires products.manage', function () {
    $this->withToken(User::factory()->create()->createToken('store', ['store'])->plainTextToken)
        ->getJson(route('admin.products.index'))
        ->assertForbidden();
});

describe('video link (REQ20)', function () {
    it('saves, audits, copies and shows the link on the product page only', function () {
        adminAs('staff');
        $product = Product::factory()->published()->create(['slug' => 'camera']);
        $url = 'https://www.youtube.com/watch?v=abc';

        $this->patchJson(route('admin.products.update', $product), ['video_url' => $url])
            ->assertOk()
            ->assertJsonPath('data.video_url', $url);
        $this->postJson(route('admin.products.duplicate', $product))->assertCreated()->assertJsonPath('data.video_url', $url);

        $this->getJson(route('store.products.show', 'camera'))->assertOk()->assertJsonPath('data.video_url', $url);
        $this->getJson(route('store.products.index'))->assertOk()->assertJsonMissingPath('data.0.video_url');
        expect(AuditLog::query()->where('action', 'product.updated')->sole())
            ->before->toBe(['video_url' => null])
            ->after->toBe(['video_url' => $url]);
    });

    it('clears an empty link', function () {
        adminAs('staff');
        $product = Product::factory()->create(['video_url' => 'https://example.com/v']);

        $this->patchJson(route('admin.products.update', $product), ['video_url' => ''])->assertOk()->assertJsonPath('data.video_url', null);
    });

    it('refuses anything but an https address of 255 characters at most', function (string $url) {
        adminAs('staff');

        $this->patchJson(route('admin.products.update', Product::factory()->create()), ['video_url' => $url])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['video_url'], 'details');
    })->with([
        'http' => ['http://example.com/v'],
        'a script' => ['javascript:alert(1)'],
        'no scheme' => ['youtube.com/watch'],
        'too long' => ['https://example.com/'.str_repeat('a', 240)],
    ]);
});

it('drops the barcodes in a duplicated product', function () {
    adminAs('owner');
    $source = Product::factory()->published()->create();
    $source->variants()->first()->update(['barcode' => '6281234567890']);

    $response = $this->postJson(route('admin.products.duplicate', $source))
        ->assertCreated()
        ->assertJsonPath('data.variants.0.barcode', null);

    expect($source->variants()->value('barcode'))->toBe('6281234567890')
        ->and(Variant::where('product_id', $response->json('data.id'))->value('barcode'))->toBeNull();
});

describe('several products at once', function () {
    it('shows or hides them, auditing each product that changed', function () {
        adminAs('staff');
        $hidden = Product::factory()->count(2)->create(['is_visible' => false]);
        $shown = Product::factory()->create(['is_visible' => true]);

        $this->patchJson(route('admin.products.bulk-visibility'), ['ids' => [...$hidden->modelKeys(), $shown->id], 'is_visible' => true])
            ->assertOk()
            ->assertExactJson(['data' => ['changed' => 2]]);

        expect(Product::query()->where('is_visible', true)->count())->toBe(3)
            ->and(AuditLog::query()->where('action', 'product.visibility_changed')->count())->toBe(2);
    });

    it('moves them to a leaf category, auditing each product', function () {
        adminAs('staff');
        $target = Category::factory()->create();
        $products = Product::factory()->count(2)->create();

        $this->patchJson(route('admin.products.bulk-category'), ['ids' => $products->modelKeys(), 'category_id' => $target->id])
            ->assertOk()
            ->assertExactJson(['data' => ['changed' => 2]]);

        expect(Product::query()->where('category_id', $target->id)->count())->toBe(2)
            ->and(AuditLog::query()->where('action', 'product.updated')->count())->toBe(2);

        Category::factory()->create(['parent_id' => $target->id]);
        $this->patchJson(route('admin.products.bulk-category'), ['ids' => $products->modelKeys(), 'category_id' => $target->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['category_id'], 'details');
    });

    it('deletes them and keeps those in an order, naming them', function () {
        adminAs('owner');
        [$free, $ordered] = Product::factory()->count(2)->create()->all();
        OrderItem::factory()->create(['product_id' => $ordered->id]);

        $this->deleteJson(route('admin.products.bulk-destroy'), ['ids' => [$free->id, $ordered->id]])
            ->assertOk()
            ->assertExactJson(['data' => ['deleted' => [$free->id], 'in_use' => [$ordered->id]]]);

        expect($free->fresh())->toBeNull()
            ->and($ordered->fresh())->not->toBeNull()
            ->and(AuditLog::query()->where('action', 'product.deleted')->count())->toBe(1);
    });

    it('leaves deleting to the owner', function () {
        adminAs('staff');
        $product = Product::factory()->create();

        $this->deleteJson(route('admin.products.bulk-destroy'), ['ids' => [$product->id]])->assertForbidden();
        expect($product->fresh())->not->toBeNull();
    });

    it('validates the ids', function (Closure $ids) {
        adminAs('staff');

        $this->patchJson(route('admin.products.bulk-visibility'), ['ids' => $ids(), 'is_visible' => true])
            ->assertUnprocessable();
    })->with([
        'none' => [fn () => []],
        'an unknown id' => [fn () => [999999]],
        'more than 100' => [fn () => range(1, 101)],
    ]);
});
