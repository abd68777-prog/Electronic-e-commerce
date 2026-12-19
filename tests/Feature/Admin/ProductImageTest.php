<?php

use App\Jobs\ProcessProductImage;
use App\Models\AuditLog;
use App\Models\OptionType;
use App\Models\OptionValue;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\User;
use App\Models\Variant;
use App\Services\Catalog\ProductImageService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    $this->withHeader('Accept-Language', '');
    Storage::fake('public');
    Storage::fake('local');

    $this->product = Product::factory()->create(['search_text' => '']);
    Variant::factory()->for($this->product)->create(['combination_key' => 'default', 'retail_price' => '100.00']);
});

function mediaAdmin(string $type): void
{
    test()->withToken(User::factory()->{$type}()->create()->createToken('admin', ['admin'])->plainTextToken);
}

/**
 * @param  list<UploadedFile>  $files
 */
function uploadImages(Product $product, array $files, ?int $optionValueId = null): TestResponse
{
    return test()->post(route('admin.products.images.store', $product), array_filter([
        'images' => $files,
        'option_value_id' => $optionValueId,
    ]), ['Accept' => 'application/json']);
}

/**
 * A real JPEG whose EXIF says "rotate 90° clockwise" (orientation 6).
 */
function jpegWithExifOrientation(int $width, int $height): UploadedFile
{
    $image = imagecreatetruecolor($width, $height);
    ob_start();
    imagejpeg($image);
    $jpeg = ob_get_clean();

    // TIFF header (little endian), one IFD entry: Orientation (0x0112), SHORT, 1, value 6.
    $tiff = 'II'.pack('v', 42).pack('V', 8).pack('v', 1).pack('vvVvv', 0x0112, 3, 1, 6, 0).pack('V', 0);
    $app1 = "Exif\0\0".$tiff;
    $segment = "\xFF\xE1".pack('n', strlen($app1) + 2).$app1;

    return UploadedFile::fake()->createWithContent('photo.jpg', substr($jpeg, 0, 2).$segment.substr($jpeg, 2));
}

/**
 * @return array{0: int, 1: int}
 */
function webpSize(string $path): array
{
    $info = getimagesizefromstring(Storage::disk('public')->get($path));

    expect($info[2])->toBe(IMAGETYPE_WEBP);

    return [$info[0], $info[1]];
}

describe('POST /admin/products/{id}/images', function () {
    it('turns a 3000px jpeg into three WebP files of 320, 800 and 1600 without EXIF', function () {
        mediaAdmin('staff');

        $response = uploadImages($this->product, [jpegWithExifOrientation(3000, 2000)])->assertCreated();

        $image = ProductImage::query()->sole();
        expect($image->isProcessing())->toBeFalse();

        // EXIF orientation is applied first: the 3000×2000 photo stands upright as 2000×3000.
        expect(webpSize("{$image->path_base}-lg.webp"))->toBe([1600, 2400])
            ->and(webpSize("{$image->path_base}-md.webp"))->toBe([800, 1200])
            ->and(webpSize("{$image->path_base}-sm.webp"))->toBe([320, 480])
            ->and($image->only('width', 'height'))->toBe(['width' => 1600, 'height' => 2400]);

        foreach (['sm', 'md', 'lg'] as $size) {
            $contents = Storage::disk('public')->get("{$image->path_base}-{$size}.webp");
            expect($contents)->not->toContain('Exif')->not->toContain('EXIF');
        }

        expect($image->path_base)->toStartWith("products/{$this->product->id}/");
        expect(Storage::disk('local')->allFiles())->toBe([]);
        $response->assertJsonPath('data.0.processing', false)
            ->assertJsonPath('data.0.image.lg', Storage::disk('public')->url("{$image->path_base}-lg.webp"));
    });

    it('never scales a small image up', function () {
        mediaAdmin('owner');

        uploadImages($this->product, [UploadedFile::fake()->image('small.png', 500, 250)])->assertCreated();

        $base = ProductImage::query()->sole()->path_base;
        expect(webpSize("{$base}-lg.webp"))->toBe([500, 250])
            ->and(webpSize("{$base}-md.webp"))->toBe([500, 250])
            ->and(webpSize("{$base}-sm.webp"))->toBe([320, 160]);
    });

    it('answers processing first and fills the image once the queue runs', function () {
        Queue::fake();
        mediaAdmin('staff');

        uploadImages($this->product, [UploadedFile::fake()->image('a.jpg', 900, 900)])
            ->assertCreated()
            ->assertJsonPath('data.0.processing', true)
            ->assertJsonPath('data.0.image', null);

        $image = ProductImage::query()->sole();
        expect($this->product->fresh()->is_publishable)->toBeFalse();
        Queue::assertPushed(ProcessProductImage::class, fn (ProcessProductImage $job) => $job->imageId === $image->id);

        (new ProcessProductImage($image->id))->handle(app(ProductImageService::class));

        $this->getJson(route('admin.products.show', $this->product))
            ->assertOk()
            ->assertJsonPath('data.images.0.processing', false)
            ->assertJsonPath('data.images.0.image.md', Storage::disk('public')->url("{$image->path_base}-md.webp"));
        expect($this->product->fresh()->is_publishable)->toBeTrue();
    });

    it('rejects a file by its content, size or the image limit', function (Closure $file, int $existing) {
        mediaAdmin('staff');
        ProductImage::factory()->count($existing)->for($this->product)->create();

        uploadImages($this->product, [$file()])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_FAILED');

        expect(ProductImage::query()->count())->toBe($existing);
        expect(Storage::disk('local')->allFiles())->toBe([]);
    })->with([
        'php code named .jpg' => [fn () => UploadedFile::fake()->createWithContent('shell.jpg', '<?php system($_GET["c"]); ?>'), 0],
        'a gif' => [fn () => UploadedFile::fake()->image('a.gif', 50, 50), 0],
        'a 6 MB file' => [fn () => UploadedFile::fake()->image('big.jpg', 100, 100)->size(6144), 0],
        'the sixteenth image' => [fn () => UploadedFile::fake()->image('a.jpg', 50, 50), 15],
    ]);

    it('links the images to a value of the product only', function () {
        mediaAdmin('staff');
        $color = OptionType::factory()->swatch()->create();
        $black = OptionValue::factory()->for($color)->create();
        $this->product->optionTypes()->attach($color->id, ['position' => 1]);
        $foreign = OptionValue::factory()->create();

        uploadImages($this->product, [UploadedFile::fake()->image('a.jpg', 50, 50)], $foreign->id)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('option_value_ids', 'details');

        uploadImages($this->product, [UploadedFile::fake()->image('a.jpg', 50, 50)], $black->id)
            ->assertCreated()
            ->assertJsonPath('data.0.option_value_id', $black->id);
    });

    it('refuses a value of a type the pictures do not change with (REQ14)', function () {
        mediaAdmin('staff');
        $storage = OptionType::factory()->create(['has_images' => false]);
        $size = OptionValue::factory()->for($storage)->create();
        $this->product->optionTypes()->attach($storage->id, ['position' => 1]);

        uploadImages($this->product, [UploadedFile::fake()->image('a.jpg', 50, 50)], $size->id)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('option_value_ids', 'details');
        expect(ProductImage::query()->count())->toBe(0);

        $image = ProductImage::factory()->for($this->product)->create();
        $this->patchJson(route('admin.products.images.update', [$this->product, $image]), ['option_value_id' => $size->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('option_value_ids', 'details');
        expect($image->fresh()->valueIds())->toBe([]);
    });

    it('is closed to an admin without products.manage', function () {
        $this->withToken(User::factory()->customer()->create()->createToken('store', ['store'])->plainTextToken);

        uploadImages($this->product, [UploadedFile::fake()->image('a.jpg', 50, 50)])->assertStatus(403);
    });
});

describe('managing product images', function () {
    beforeEach(function () {
        mediaAdmin('staff');
        uploadImages($this->product, [
            UploadedFile::fake()->image('a.jpg', 50, 50),
            UploadedFile::fake()->image('b.jpg', 50, 50),
        ])->assertCreated();
        [$this->first, $this->second] = ProductImage::query()->orderBy('id')->get()->all();
    });

    it('deletes the image and its three files', function () {
        $this->deleteJson(route('admin.products.images.destroy', [$this->product, $this->first]))->assertNoContent();

        expect(ProductImage::query()->find($this->first->id))->toBeNull();
        foreach (['sm', 'md', 'lg'] as $size) {
            Storage::disk('public')->assertMissing("{$this->first->path_base}-{$size}.webp");
            Storage::disk('public')->assertExists("{$this->second->path_base}-{$size}.webp");
        }
    });

    it('makes the product unpublishable when its last image goes', function () {
        expect($this->product->fresh()->is_publishable)->toBeTrue();

        $this->deleteJson(route('admin.products.images.destroy', [$this->product, $this->first]))->assertNoContent();
        $this->deleteJson(route('admin.products.images.destroy', [$this->product, $this->second]))->assertNoContent();

        expect($this->product->fresh()->is_publishable)->toBeFalse();
    });

    it('sorts with every image of the product only', function () {
        $this->putJson(route('admin.products.images.sort', $this->product), ['ids' => [$this->first->id]])
            ->assertUnprocessable();

        $this->putJson(route('admin.products.images.sort', $this->product), ['ids' => [$this->second->id, $this->first->id]])
            ->assertNoContent();

        expect($this->product->images()->pluck('id')->all())->toBe([$this->second->id, $this->first->id]);
    });

    it('links an image to a value and back to general', function () {
        $color = OptionType::factory()->swatch()->create();
        $black = OptionValue::factory()->for($color)->create();
        $this->product->optionTypes()->attach($color->id, ['position' => 1]);

        $this->patchJson(route('admin.products.images.update', [$this->product, $this->first]), ['option_value_id' => $black->id])
            ->assertOk()
            ->assertJsonPath('data.option_value_id', $black->id);

        $this->patchJson(route('admin.products.images.update', [$this->product, $this->first]), ['option_value_id' => OptionValue::factory()->create()->id])
            ->assertUnprocessable();

        $this->patchJson(route('admin.products.images.update', [$this->product, $this->first]), ['option_value_id' => null])
            ->assertOk()
            ->assertJsonPath('data.option_value_id', null);
    });

    it('does not reach an image through another product', function () {
        $other = Product::factory()->create();

        $this->deleteJson(route('admin.products.images.destroy', [$other, $this->first]))->assertNotFound();
        expect(ProductImage::query()->find($this->first->id))->not->toBeNull();
    });
});

describe('pictures of a combination (REQ15)', function () {
    beforeEach(function () {
        mediaAdmin('staff');
        $color = OptionType::factory()->swatch()->create();
        $size = OptionType::factory()->create(['has_images' => true]);
        $this->storage = OptionType::factory()->create(['has_images' => false]);
        [$this->red, $this->black] = OptionValue::factory()->for($color)->count(2)->create()->all();
        [$this->inch55, $this->inch65] = OptionValue::factory()->for($size)->count(2)->create()->all();
        $this->product->optionTypes()->attach($color->id, ['position' => 1]);
        $this->product->optionTypes()->attach($size->id, ['position' => 2]);
    });

    it('uploads pictures of a combination and links one back to general', function () {
        $id = $this->post(route('admin.products.images.store', $this->product), [
            'images' => [UploadedFile::fake()->image('a.jpg', 50, 50)],
            'option_value_ids' => [$this->inch55->id, $this->red->id],
        ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.0.option_value_ids', collect([$this->red->id, $this->inch55->id])->sort()->values()->all())
            ->assertJsonPath('data.0.option_value_id', null)
            ->json('data.0.id');

        $this->patchJson(route('admin.products.images.update', [$this->product, $id]), ['option_value_ids' => [$this->black->id]])
            ->assertOk()
            ->assertJsonPath('data.option_value_ids', [$this->black->id])
            ->assertJsonPath('data.option_value_id', $this->black->id);

        $this->patchJson(route('admin.products.images.update', [$this->product, $id]), ['option_value_ids' => []])
            ->assertOk()
            ->assertJsonPath('data.option_value_ids', []);

        expect(DB::table('product_image_values')->count())->toBe(0)
            ->and(AuditLog::query()->where('action', 'product_image.updated')->latest('id')->first()->only('before', 'after'))
            ->toBe(['before' => ['option_value_ids' => [$this->black->id]], 'after' => ['option_value_ids' => null]]);
    });

    it('refuses two values of one option, a value of another product and a type without pictures', function (Closure $values) {
        $image = ProductImage::factory()->for($this->product)->create();

        $this->patchJson(route('admin.products.images.update', [$this->product, $image]), ['option_value_ids' => $values()])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('option_value_ids', 'details');
        expect($image->fresh()->valueIds())->toBe([]);
    })->with([
        'two colours' => [fn () => [test()->red->id, test()->black->id]],
        'another product' => [fn () => [test()->red->id, OptionValue::factory()->create()->id]],
        'storage size' => [fn () => [OptionValue::factory()->for(test()->storage)->create()->id]],
        'nothing sent' => [fn () => 'x'],
    ]);

    it('shows the store the picture of the chosen combination, the most specific first', function () {
        $general = ProductImage::factory()->for($this->product)->create(['sort' => 1]);
        $red = ProductImage::factory()->for($this->product)->create(['sort' => 2]);
        $red->values()->attach($this->red->id);
        $red55 = ProductImage::factory()->for($this->product)->create(['sort' => 3]);
        $red55->values()->attach([$this->red->id, $this->inch55->id]);
        $images = $this->product->images()->get();

        expect(ProductImage::pickFor($images, [$this->red->id, $this->inch55->id])->id)->toBe($red55->id)
            ->and(ProductImage::pickFor($images, [$this->red->id, $this->inch65->id])->id)->toBe($red->id)
            ->and(ProductImage::pickFor($images, [$this->black->id, $this->inch55->id])->id)->toBe($general->id);
    });

    it('keeps a value with pictures from being deleted, and copies the links with the product', function () {
        $image = ProductImage::factory()->for($this->product)->create();
        $image->values()->attach([$this->red->id, $this->inch55->id]);

        $this->withToken(User::factory()->owner()->create()->createToken('admin', ['admin'])->plainTextToken);
        $this->deleteJson(route('admin.option-types.values.destroy', [$this->red->option_type_id, $this->red]))->assertConflict();

        $copyId = $this->postJson(route('admin.products.duplicate', $this->product))->assertCreated()->json('data.id');
        expect(Product::query()->find($copyId)->images()->sole()->valueIds())->toBe($image->valueIds());
    });
});
