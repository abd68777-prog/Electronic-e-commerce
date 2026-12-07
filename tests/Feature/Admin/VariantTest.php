<?php

use App\Enums\OptionDisplay;
use App\Enums\VariantStatus;
use App\Models\OptionType;
use App\Models\OptionValue;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\User;
use App\Models\Variant;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    $this->withHeader('Accept-Language', '');

    $color = OptionType::factory()->create(['name_ar' => 'اللون', 'display' => OptionDisplay::Swatch]);
    $capacity = OptionType::factory()->create(['name_ar' => 'السعة']);

    $this->color = $color;
    $this->capacity = $capacity;
    $this->black = OptionValue::factory()->for($color)->create(['name_ar' => 'أسود', 'color_hex' => '#000000']);
    $this->white = OptionValue::factory()->for($color)->create(['name_ar' => 'أبيض', 'color_hex' => '#FFFFFF']);
    $this->gb128 = OptionValue::factory()->for($capacity)->create(['name_ar' => '128GB']);
    $this->gb256 = OptionValue::factory()->for($capacity)->create(['name_ar' => '256GB']);

    $this->product = Product::factory()->create(['search_text' => '']);
    Variant::factory()->for($this->product)->create(['combination_key' => 'default', 'retail_price' => null]);
    ProductImage::factory()->for($this->product)->create();
});

function asAdmin(string $type): void
{
    test()->withToken(User::factory()->{$type}()->create()->createToken('admin', ['admin'])->plainTextToken);
}

/**
 * @param  array<int, list<int>>  $types  option_type_id => value ids
 */
function putOptions(Product $product, array $types, bool $confirm = true): TestResponse
{
    return test()->putJson(route('admin.products.options', $product), [
        'option_types' => collect($types)->map(fn (array $ids, int $typeId) => ['option_type_id' => $typeId, 'value_ids' => $ids])->values()->all(),
        'confirm' => $confirm,
    ]);
}

function activeKeys(Product $product): array
{
    return $product->variants()->where('status', VariantStatus::Active)->orderBy('sort')->pluck('combination_key')->all();
}

describe('PUT /admin/products/{id}/options', function () {
    it('generates the variants of two colors and two capacities with keys and labels', function () {
        asAdmin('staff');

        $response = putOptions($this->product, [
            $this->color->id => [$this->black->id, $this->white->id],
            $this->capacity->id => [$this->gb128->id, $this->gb256->id],
        ])->assertOk();

        $key = fn (OptionValue ...$values) => collect($values)->pluck('id')->sort()->implode('-');

        expect(activeKeys($this->product))->toBe([
            $key($this->black, $this->gb128), $key($this->black, $this->gb256),
            $key($this->white, $this->gb128), $key($this->white, $this->gb256),
        ])->and($this->product->variants()->where('combination_key', 'default')->value('status'))->toBe(VariantStatus::Archived);

        $response->assertJsonPath('data.variants.0.label_ar', 'أسود / 128GB')
            ->assertJsonPath('data.variants.0.retail_price', null)
            ->assertJsonPath('data.variants.0.is_available', true)
            ->assertJsonPath('data.variants.4.status', 'archived')
            ->assertJsonPath('data.option_types.0.option_type_id', $this->color->id)
            ->assertJsonPath('data.option_types.1.position', 2)
            ->assertJsonPath('data.missing_requirements', ['priced_variant']);
    });

    it('asks for confirmation before changing the option types', function () {
        asAdmin('staff');

        putOptions($this->product, [$this->color->id => [$this->black->id]], confirm: false)
            ->assertConflict()
            ->assertJsonPath('code', 'CONFIRMATION_REQUIRED')
            ->assertJsonPath('details.variants_to_archive.0.label_ar', 'الافتراضي');

        expect(activeKeys($this->product))->toBe(['default']);
    });

    it('asks for confirmation before archiving a priced variant, then archives it and brings it back', function () {
        asAdmin('staff');
        putOptions($this->product, [$this->color->id => [$this->black->id, $this->white->id]]);
        $white = $this->product->variants()->where('combination_key', (string) $this->white->id)->first();
        $white->update(['retail_price' => '150.00', 'wholesale_price' => '140.00']);

        putOptions($this->product, [$this->color->id => [$this->black->id]], confirm: false)
            ->assertConflict()
            ->assertJsonPath('code', 'CONFIRMATION_REQUIRED')
            ->assertJsonPath('details.variants_to_archive', [['id' => $white->id, 'label_ar' => 'أبيض']]);
        expect($white->fresh()->status)->toBe(VariantStatus::Active);

        putOptions($this->product, [$this->color->id => [$this->black->id]])->assertOk();
        expect($white->fresh()->status)->toBe(VariantStatus::Archived);

        putOptions($this->product, [$this->color->id => [$this->black->id, $this->white->id]], confirm: false)->assertOk();
        expect($white->fresh()->only(['status', 'retail_price']))->toBe(['status' => VariantStatus::Active, 'retail_price' => '150.00'])
            ->and($this->product->variants()->count())->toBe(3);
    });

    it('archives nothing unpriced without asking when only values change', function () {
        asAdmin('staff');
        putOptions($this->product, [$this->color->id => [$this->black->id, $this->white->id]]);

        putOptions($this->product, [$this->color->id => [$this->black->id]], confirm: false)->assertOk();

        expect(activeKeys($this->product))->toBe([(string) $this->black->id]);
    });

    it('goes back to a single default variant without options', function () {
        asAdmin('staff');
        $default = $this->product->variants()->first();
        putOptions($this->product, [$this->color->id => [$this->black->id]]);

        putOptions($this->product, [])->assertOk()->assertJsonPath('data.option_types', []);

        expect(activeKeys($this->product))->toBe(['default'])
            ->and($this->product->variants()->where('status', VariantStatus::Active)->value('id'))->toBe($default->id);
    });

    it('rejects invalid option types and values', function (Closure $payload, string $field) {
        asAdmin('staff');

        $this->putJson(route('admin.products.options', $this->product), ['option_types' => $payload($this), 'confirm' => true])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([$field], 'details');

        expect(activeKeys($this->product))->toBe(['default']);
    })->with([
        'a third type' => [fn ($test) => [
            ['option_type_id' => $test->color->id, 'value_ids' => [$test->black->id]],
            ['option_type_id' => $test->capacity->id, 'value_ids' => [$test->gb128->id]],
            ['option_type_id' => OptionValue::factory()->create()->option_type_id, 'value_ids' => [1]],
        ], 'option_types'],
        'a value of another type' => [fn ($test) => [['option_type_id' => $test->color->id, 'value_ids' => [$test->gb128->id]]], 'option_types.0.value_ids'],
        'no values' => [fn ($test) => [['option_type_id' => $test->color->id, 'value_ids' => []]], 'option_types.0.value_ids'],
        'a new hidden value' => [fn ($test) => [['option_type_id' => $test->color->id, 'value_ids' => [OptionValue::factory()->for($test->color)->create(['is_hidden' => true, 'color_hex' => '#111111'])->id]]], 'option_types.0.value_ids'],
    ]);
});

describe('PUT /admin/products/{id}/variants', function () {
    it('saves prices and recomputes the display columns', function () {
        asAdmin('owner');
        $variant = $this->product->variants()->first();

        $this->putJson(route('admin.products.variants', $this->product), ['variants' => [
            ['id' => $variant->id, 'retail_price' => '199.00', 'wholesale_price' => '180.00', 'compare_at_price' => '250.00'],
        ]])
            ->assertOk()
            ->assertJsonPath('data.variants.0.retail_price', '199.00')
            ->assertJsonPath('data.variants.0.wholesale_price', '180.00')
            ->assertJsonPath('data.variants.0.effective_wholesale_price', '180.00')
            ->assertJsonPath('data.is_publishable', true);

        expect($this->product->fresh()->only(['display_retail_price', 'display_compare_at_price', 'display_variant_id']))
            ->toBe(['display_retail_price' => '199.00', 'display_compare_at_price' => '250.00', 'display_variant_id' => $variant->id]);
    });

    it('forbids staff to send any price field and changes nothing', function () {
        asAdmin('staff');
        $variant = $this->product->variants()->first();

        $this->putJson(route('admin.products.variants', $this->product), ['variants' => [
            ['id' => $variant->id, 'retail_price' => '199.00', 'is_available' => false],
        ]])->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');

        expect($variant->fresh()->only(['retail_price', 'is_available']))->toBe(['retail_price' => null, 'is_available' => true]);
    });

    it('lets staff change availability and order, without the wholesale keys in the answer', function () {
        asAdmin('staff');
        $variant = $this->product->variants()->first();
        $variant->update(['retail_price' => '100.00', 'wholesale_price' => '90.00']);

        $this->putJson(route('admin.products.variants', $this->product), ['variants' => [
            ['id' => $variant->id, 'is_available' => false, 'sort' => 3],
        ]])
            ->assertOk()
            ->assertJsonPath('data.variants.0.is_available', false)
            ->assertJsonPath('data.variants.0.sort', 3)
            ->assertJsonPath('data.is_available', false)
            ->assertJsonMissingPath('data.variants.0.wholesale_price')
            ->assertJsonMissingPath('data.variants.0.effective_wholesale_price');
    });

    it('rejects inconsistent prices', function (array $prices, string $field) {
        asAdmin('owner');
        $variant = $this->product->variants()->first();

        $this->putJson(route('admin.products.variants', $this->product), ['variants' => [['id' => $variant->id, ...$prices]]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(["variants.0.{$field}"], 'details');

        expect($variant->fresh()->retail_price)->toBeNull();
    })->with([
        'compare_at equal to retail' => [['retail_price' => '100.00', 'compare_at_price' => '100.00'], 'compare_at_price'],
        'compare_at below retail' => [['retail_price' => '100.00', 'compare_at_price' => '90.00'], 'compare_at_price'],
        'wholesale above retail' => [['retail_price' => '100.00', 'wholesale_price' => '110.00'], 'wholesale_price'],
        'not two decimals' => [['retail_price' => '100'], 'retail_price'],
        'zero' => [['retail_price' => '0.00'], 'retail_price'],
    ]);

    it('rejects a variant of another product or an archived one', function (Closure $variant) {
        asAdmin('owner');

        $this->putJson(route('admin.products.variants', $this->product), ['variants' => [['id' => $variant($this->product)->id, 'is_available' => false]]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['variants.0.id'], 'details');
    })->with([
        'another product' => [fn (Product $product) => Variant::factory()->create()],
        'archived' => [fn (Product $product) => Variant::factory()->for($product)->create(['combination_key' => 'old', 'status' => VariantStatus::Archived])],
    ]);
});

it('toggles the availability of a variant and the product', function () {
    asAdmin('staff');
    $variant = $this->product->variants()->first();
    $variant->update(['retail_price' => '100.00', 'wholesale_price' => '90.00']);

    $this->patchJson(route('admin.variants.availability', $variant), ['is_available' => false])
        ->assertOk()
        ->assertJsonPath('data.id', $variant->id)
        ->assertJsonPath('data.is_available', false)
        ->assertJsonPath('data.label_ar', 'الافتراضي')
        ->assertJsonMissingPath('data.wholesale_price');

    expect($this->product->fresh()->is_available)->toBeFalse();
});

describe('barcodes', function () {
    /**
     * @param  list<array<string, mixed>>  $variants
     */
    function putVariants(Product $product, array $variants): TestResponse
    {
        return test()->putJson(route('admin.products.variants', $product), ['variants' => $variants]);
    }

    it('saves a barcode, shows it and clears it, also for staff', function () {
        asAdmin('staff');
        $variant = $this->product->variants()->first();
        $variant->update(['retail_price' => '100.00', 'wholesale_price' => null]);

        putVariants($this->product, [['id' => $variant->id, 'barcode' => '6281234567890']])
            ->assertOk()
            ->assertJsonPath('data.variants.0.barcode', '6281234567890');

        putVariants($this->product, [['id' => $variant->id, 'barcode' => null]])
            ->assertOk()
            ->assertJsonPath('data.variants.0.barcode', null);
    });

    it('accepts 8 to 14 digits only', function (string $barcode) {
        asAdmin('owner');

        putVariants($this->product, [['id' => $this->product->variants()->value('id'), 'barcode' => $barcode]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('variants.0.barcode', 'details');
    })->with(['seven digits' => '1234567', 'fifteen digits' => '123456789012345', 'a letter' => '12345678A']);

    it('refuses a barcode used by another product, active or archived', function (VariantStatus $status) {
        asAdmin('owner');
        Variant::factory()->for(Product::factory())->create(['barcode' => '12345678', 'status' => $status]);

        putVariants($this->product, [['id' => $this->product->variants()->value('id'), 'barcode' => '12345678']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('variants.0.barcode', 'details');
    })->with(['active' => VariantStatus::Active, 'archived' => VariantStatus::Archived]);

    it('refuses a barcode used by another active variant of the same product', function () {
        asAdmin('owner');
        putOptions($this->product, [$this->color->id => [$this->black->id, $this->white->id]])->assertOk();
        [$black, $white] = $this->product->variants()->where('status', VariantStatus::Active)->orderBy('sort')->get()->all();
        $black->update(['barcode' => '12345678']);

        putVariants($this->product, [['id' => $white->id, 'barcode' => '12345678']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('variants.0.barcode', 'details');
    });

    it('refuses the same barcode twice in one request', function () {
        asAdmin('owner');
        putOptions($this->product, [$this->color->id => [$this->black->id, $this->white->id]])->assertOk();
        $ids = $this->product->variants()->where('status', VariantStatus::Active)->pluck('id');

        putVariants($this->product, [['id' => $ids[0], 'barcode' => '12345678'], ['id' => $ids[1], 'barcode' => '12345678']])
            ->assertUnprocessable();
    });

    it('swaps the barcodes of two variants', function () {
        asAdmin('owner');
        putOptions($this->product, [$this->color->id => [$this->black->id, $this->white->id]])->assertOk();
        [$black, $white] = $this->product->variants()->where('status', VariantStatus::Active)->orderBy('sort')->get()->all();
        $black->update(['barcode' => '11111111']);
        $white->update(['barcode' => '22222222']);

        putVariants($this->product, [['id' => $black->id, 'barcode' => '22222222'], ['id' => $white->id, 'barcode' => '11111111']])->assertOk();

        expect($black->fresh()->barcode)->toBe('22222222')->and($white->fresh()->barcode)->toBe('11111111');
    });

    it('keeps the barcode of an archived variant and moves it to a new variant of the same product', function () {
        asAdmin('owner');
        putOptions($this->product, [$this->color->id => [$this->black->id]])->assertOk();
        $black = $this->product->variants()->where('status', VariantStatus::Active)->sole();
        $black->update(['barcode' => '6281234567890']);

        putOptions($this->product, [$this->capacity->id => [$this->gb128->id]])->assertOk();
        expect($black->fresh())->status->toBe(VariantStatus::Archived)->barcode->toBe('6281234567890');

        $new = $this->product->variants()->where('status', VariantStatus::Active)->sole();
        putVariants($this->product, [['id' => $new->id, 'barcode' => '6281234567890']])
            ->assertOk()
            ->assertJsonPath('data.variants.0.barcode', '6281234567890');

        expect($black->fresh()->barcode)->toBeNull();
    });

    it('finds the product by a barcode in the admin list, archived variants included', function () {
        asAdmin('staff');
        $this->product->variants()->first()->update(['barcode' => '6281234567890', 'status' => VariantStatus::Archived]);
        Product::factory()->create();

        $this->getJson(route('admin.products.index', ['q' => '6281234567890']))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $this->product->id);
    });
});
