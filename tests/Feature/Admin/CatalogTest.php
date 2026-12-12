<?php

use App\Enums\CouponScope;
use App\Enums\OptionDisplay;
use App\Jobs\RecomputeCategoryProducts;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Coupon;
use App\Models\OptionType;
use App\Models\OptionValue;
use App\Models\Product;
use App\Models\User;
use App\Models\Variant;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $this->withHeader('Accept-Language', '');
});

function actingAsOwner(): void
{
    test()->withToken(User::factory()->owner()->create()->createToken('admin', ['admin'])->plainTextToken);
}

function actingAsStaff(): void
{
    test()->withToken(User::factory()->staff()->create()->createToken('admin', ['admin'])->plainTextToken);
}

describe('categories', function () {
    it('lists main categories in order with their subcategories and product counts', function () {
        actingAsStaff();
        $second = Category::factory()->create(['sort' => 2]);
        $first = Category::factory()->create(['sort' => 1]);
        $child = Category::factory()->create(['parent_id' => $first->id]);
        Product::factory()->count(2)->create(['category_id' => $child->id]);
        Product::factory()->create(['category_id' => $second->id]);

        $this->getJson(route('admin.categories.index'))
            ->assertOk()
            ->assertJsonPath('data.0.id', $first->id)
            ->assertJsonPath('data.0.products_count', 2)
            ->assertJsonPath('data.0.children.0.id', $child->id)
            ->assertJsonPath('data.0.children.0.products_count', 2)
            ->assertJsonPath('data.1.id', $second->id)
            ->assertJsonPath('data.1.products_count', 1);
    });

    it('rejects a third level', function () {
        actingAsOwner();
        $child = Category::factory()->create(['parent_id' => Category::factory()->create()->id]);

        $this->postJson(route('admin.categories.store'), ['name_ar' => 'فرع', 'parent_id' => $child->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['parent_id'], 'details');
    });

    it('rejects a subcategory under a main category that holds products', function () {
        actingAsOwner();
        $main = Category::factory()->create();
        Product::factory()->create(['category_id' => $main->id]);

        $this->postJson(route('admin.categories.store'), ['name_ar' => 'فرع', 'parent_id' => $main->id])
            ->assertUnprocessable()
            ->assertJsonPath('details.parent_id.0', 'انقل منتجات هذا التصنيف إلى فروعه أولاً.');
    });

    it('does not move a main category with subcategories under another one', function () {
        actingAsOwner();
        $main = Category::factory()->create();
        Category::factory()->create(['parent_id' => $main->id]);

        $this->patchJson(route('admin.categories.update', $main), ['parent_id' => Category::factory()->create()->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['parent_id'], 'details');
    });

    it('generates a unique slug when none is sent', function () {
        actingAsOwner();
        Category::factory()->create(['slug' => 'phones']);

        $this->postJson(route('admin.categories.store'), ['name_ar' => 'موبايلات', 'name_en' => 'Phones'])
            ->assertCreated()
            ->assertJsonPath('data.slug', 'phones-2');
    });

    it('deletes an empty category and refuses one in use', function (Closure $setup, int $status, ?string $usedBy) {
        actingAsOwner();
        $category = Category::factory()->create();
        $setup($category);

        $response = $this->deleteJson(route('admin.categories.destroy', $category))->assertStatus($status);

        if ($status === 409) {
            $response->assertJsonPath('code', 'IN_USE')
                ->assertJsonPath('details', array_merge(['products_count' => 0, 'children_count' => 0, 'coupons_count' => 0], [$usedBy => 1]));
            expect($category->fresh())->not->toBeNull();
        } else {
            expect($category->fresh())->toBeNull();
        }
    })->with([
        'empty' => [fn (Category $category) => null, 204, null],
        'with products' => [fn (Category $category) => Product::factory()->create(['category_id' => $category->id]), 409, 'products_count'],
        'with subcategories' => [fn (Category $category) => Category::factory()->create(['parent_id' => $category->id]), 409, 'children_count'],
        'scope of a coupon' => [fn (Category $category) => Coupon::factory()->create(['scope' => CouponScope::Category, 'category_id' => $category->id]), 409, 'coupons_count'],
    ]);

    it('lets staff create a category without the wholesale fields, which they never see', function () {
        actingAsStaff();

        $this->postJson(route('admin.categories.store'), ['name_ar' => 'إكسسوارات'])
            ->assertCreated()
            ->assertJsonMissingPath('data.wholesale_discount_pct')
            ->assertJsonMissingPath('data.wholesale_min_qty');
    });

    it('forbids staff to send a wholesale field', function (string $field, mixed $value) {
        actingAsStaff();

        $this->postJson(route('admin.categories.store'), ['name_ar' => 'إكسسوارات', $field => $value])
            ->assertForbidden()
            ->assertJsonPath('code', 'FORBIDDEN');

        expect(Category::count())->toBe(0);
    })->with([['wholesale_discount_pct', '5.00'], ['wholesale_min_qty', 3]]);

    it('shows the wholesale fields to the owner', function () {
        actingAsOwner();

        $this->postJson(route('admin.categories.store'), ['name_ar' => 'موبايلات', 'wholesale_discount_pct' => '5', 'wholesale_min_qty' => 3])
            ->assertCreated()
            ->assertJsonPath('data.wholesale_discount_pct', '5.00')
            ->assertJsonPath('data.wholesale_min_qty', 3);
    });

    it('queues a recompute only when the wholesale fields or the names change', function (array $change) {
        Queue::fake();
        actingAsOwner();
        $category = Category::factory()->create(['wholesale_discount_pct' => '5.00']);

        $this->patchJson(route('admin.categories.update', $category), ['sort' => 4])->assertOk();
        Queue::assertNothingPushed();

        $this->patchJson(route('admin.categories.update', $category), $change)->assertOk();
        Queue::assertPushed(RecomputeCategoryProducts::class, fn (RecomputeCategoryProducts $job) => $job->categoryId === $category->id);
    })->with([
        'the wholesale discount (prices)' => [['wholesale_discount_pct' => '7.50']],
        'the name (search text, T14)' => [['name_ar' => 'اسم جديد']],
    ]);

    it('saves the order sent for one level and rejects ids of another level', function () {
        actingAsStaff();
        [$a, $b, $c] = Category::factory()->count(3)->create();
        $child = Category::factory()->create(['parent_id' => $a->id]);

        $this->putJson(route('admin.categories.sort'), ['ids' => [$c->id, $a->id, $b->id]])->assertNoContent();
        expect(Category::whereNull('parent_id')->orderBy('sort')->pluck('id')->all())->toBe([$c->id, $a->id, $b->id]);

        $this->putJson(route('admin.categories.sort'), ['ids' => [$a->id, $child->id]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['ids'], 'details');
    });
});

describe('owner-only deletes', function () {
    it('refuses every catalog delete to staff', function (string $route, Closure $parameters) {
        actingAsStaff();

        $this->deleteJson(route($route, $parameters()))->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
    })->with([
        'category' => ['admin.categories.destroy', fn () => Category::factory()->create()],
        'brand' => ['admin.brands.destroy', fn () => Brand::factory()->create()],
        'option type' => ['admin.option-types.destroy', fn () => OptionType::factory()->create()],
        'option value' => ['admin.option-types.values.destroy', function () {
            $value = OptionValue::factory()->create();

            return [$value->option_type_id, $value];
        }],
        'product' => ['admin.products.destroy', fn () => Product::factory()->create()],
    ]);
});

describe('brands', function () {
    it('deletes an unused brand and refuses one linked to a product', function () {
        actingAsOwner();
        $used = Brand::factory()->create();
        Product::factory()->create(['brand_id' => $used->id]);
        $unused = Brand::factory()->create();

        $this->deleteJson(route('admin.brands.destroy', $used))->assertConflict()->assertJsonPath('code', 'IN_USE');
        $this->deleteJson(route('admin.brands.destroy', $unused))->assertNoContent();

        expect(Brand::pluck('id')->all())->toBe([$used->id]);
    });

    it('creates, lists and sorts brands with product counts', function () {
        actingAsStaff();
        $existing = Brand::factory()->create();
        Product::factory()->create(['brand_id' => $existing->id]);

        $created = $this->postJson(route('admin.brands.store'), ['name_ar' => 'سامسونج', 'name_en' => 'Samsung', 'logo_path' => 'uploads/brand/x.webp'])
            ->assertCreated()
            ->assertJsonPath('data.slug', 'samsung')
            ->assertJsonPath('data.logo.md', config('filesystems.disks.public.url').'/uploads/brand/x.webp')
            ->json('data.id');

        $this->putJson(route('admin.brands.sort'), ['ids' => [$created, $existing->id]])->assertNoContent();

        $this->getJson(route('admin.brands.index'))
            ->assertOk()
            ->assertJsonPath('data.0.id', $created)
            ->assertJsonPath('data.1.products_count', 1);
    });
});

describe('option types and values', function () {
    it('lists types with their values and the number of products using each value', function () {
        actingAsStaff();
        $value = OptionValue::factory()->create();
        foreach (Variant::factory()->count(2)->create() as $variant) {
            $variant->values()->attach($value);
        }
        $variant = Variant::factory()->create();
        $variant->values()->attach($value);
        Variant::factory()->create(['product_id' => $variant->product_id, 'combination_key' => 'x'])->values()->attach($value);

        $this->getJson(route('admin.option-types.index'))
            ->assertOk()
            ->assertJsonPath('data.0.id', $value->option_type_id)
            ->assertJsonPath('data.0.values.0.products_count', 3);
    });

    it('requires a color for a value of a swatch type', function () {
        actingAsStaff();
        $type = OptionType::factory()->create(['display' => OptionDisplay::Swatch]);

        $this->postJson(route('admin.option-types.values.store', $type), ['name_ar' => 'أسود'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['color_hex'], 'details');

        $this->postJson(route('admin.option-types.values.store', $type), ['name_ar' => 'أسود', 'color_hex' => '#000000'])
            ->assertCreated()
            ->assertJsonPath('data.color_hex', '#000000')
            ->assertJsonPath('data.products_count', 0);
    });

    it('rejects a duplicate Arabic name within the type', function () {
        actingAsStaff();
        $value = OptionValue::factory()->create(['name_ar' => 'أسود']);

        $this->postJson(route('admin.option-types.values.store', $value->option_type_id), ['name_ar' => 'أسود'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name_ar'], 'details');

        $this->postJson(route('admin.option-types.values.store', OptionType::factory()->create()), ['name_ar' => 'أسود'])
            ->assertCreated();
    });

    it('refuses to delete a used value, which can be hidden instead', function () {
        actingAsOwner();
        $value = OptionValue::factory()->create();
        Variant::factory()->create()->values()->attach($value);

        $this->deleteJson(route('admin.option-types.values.destroy', [$value->option_type_id, $value]))
            ->assertConflict()
            ->assertJsonPath('code', 'IN_USE');

        $this->patchJson(route('admin.option-types.values.update', [$value->option_type_id, $value]), ['is_hidden' => true])
            ->assertOk()
            ->assertJsonPath('data.is_hidden', true);
    });

    it('deletes an unused value', function () {
        actingAsOwner();
        $value = OptionValue::factory()->create();

        $this->deleteJson(route('admin.option-types.values.destroy', [$value->option_type_id, $value]))->assertNoContent();

        expect($value->fresh())->toBeNull();
    });

    it('returns NOT_FOUND for a value of another type', function () {
        actingAsStaff();
        $value = OptionValue::factory()->create();

        $this->patchJson(route('admin.option-types.values.update', [OptionType::factory()->create(), $value]), ['is_hidden' => true])
            ->assertNotFound();
    });

    it('refuses to delete a type used by a product', function () {
        actingAsOwner();
        $type = OptionType::factory()->create();
        Product::factory()->create()->optionTypes()->attach($type, ['position' => 1]);

        $this->deleteJson(route('admin.option-types.destroy', $type))->assertConflict()->assertJsonPath('code', 'IN_USE');
    });

    it('saves the order of values', function () {
        actingAsStaff();
        $type = OptionType::factory()->create();
        [$a, $b] = OptionValue::factory()->count(2)->for($type)->create();

        $this->putJson(route('admin.option-types.values.sort', $type), ['ids' => [$b->id, $a->id]])->assertNoContent();

        expect($type->values()->pluck('id')->all())->toBe([$b->id, $a->id]);
    });
});

it('forbids a store token on the catalog routes', function () {
    $this->withToken(User::factory()->create()->createToken('store', ['store'])->plainTextToken)
        ->getJson(route('admin.categories.index'))
        ->assertForbidden();
});
