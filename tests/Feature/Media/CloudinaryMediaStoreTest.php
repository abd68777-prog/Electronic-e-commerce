<?php

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\User;
use App\Models\Variant;
use App\Services\HtmlSanitizer;
use App\Services\Media\CloudinaryClient;
use App\Services\Media\MediaStore;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * Cloudinary without the network: keeps what was uploaded per public id.
 */
class FakeCloudinaryClient extends CloudinaryClient
{
    /** @var array<string, string> public id => file contents, or the URL it was copied from */
    public array $assets = [];

    /** @var list<string> */
    public array $destroyed = [];

    public function __construct()
    {
        parent::__construct('cloudinary://key:secret@demo-cloud');
    }

    public function upload(string $file, string $publicId): void
    {
        $this->assets[$publicId] = str_starts_with($file, 'https://') ? $file : (string) file_get_contents($file);
    }

    public function exists(string $publicId): bool
    {
        return isset($this->assets[$publicId]);
    }

    public function destroy(array $publicIds): void
    {
        foreach ($publicIds as $publicId) {
            unset($this->assets[$publicId]);
            $this->destroyed[] = $publicId;
        }
    }
}

const CLOUDINARY_PREFIX = 'https://res.cloudinary.com/demo-cloud/image/upload/';

beforeEach(function () {
    $this->withHeader('Accept-Language', '');
    Storage::fake('public');
    Storage::fake('local');

    config(['smartlife.media.driver' => 'cloudinary', 'smartlife.media.cloudinary.folder' => 'smartlife-test']);
    $this->cloudinary = new FakeCloudinaryClient;
    app()->instance(CloudinaryClient::class, $this->cloudinary);
    app()->forgetInstance(MediaStore::class);

    $this->owner = User::factory()->owner()->create();
    $this->withToken($this->owner->createToken('admin', ['admin'])->plainTextToken);
});

it('stores a general upload once as WebP on Cloudinary, not on the server', function () {
    $response = $this->post(route('admin.uploads.store'), [
        'file' => UploadedFile::fake()->image('logo.png', 1200, 600),
        'purpose' => 'category',
    ], ['Accept' => 'application/json'])->assertCreated();

    $path = $response->json('data.path');
    $publicId = 'smartlife-test/'.substr($path, 0, -strlen('.webp'));

    expect($path)->toStartWith('uploads/category/')->toEndWith('.webp')
        ->and(array_keys($this->cloudinary->assets))->toBe([$publicId])
        ->and(substr($this->cloudinary->assets[$publicId], 8, 4))->toBe('WEBP')
        ->and($response->json('data.url'))->toBe(CLOUDINARY_PREFIX.'f_webp,q_auto/'.$publicId)
        ->and(Storage::disk('public')->allFiles())->toBe([]);

    $category = Category::factory()->create(['image_path' => $path]);

    $this->getJson(route('admin.categories.show', $category))
        ->assertOk()
        ->assertJsonPath('data.image.sm', CLOUDINARY_PREFIX.'f_webp,q_auto,c_limit,w_320/'.$publicId)
        ->assertJsonPath('data.image.md', CLOUDINARY_PREFIX.'f_webp,q_auto,c_limit,w_800/'.$publicId)
        ->assertJsonPath('data.image.lg', CLOUDINARY_PREFIX.'f_webp,q_auto,c_limit,w_1600/'.$publicId);
});

it('accepts only an uploaded path that exists on Cloudinary', function () {
    $this->putJson(route('admin.settings.store.update'), ['name_ar' => 'متجر', 'logo_path' => 'uploads/store_logo/missing.webp'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('logo_path', 'details');

    $this->cloudinary->assets['smartlife-test/uploads/store_logo/logo'] = 'webp';

    $this->putJson(route('admin.settings.store.update'), ['name_ar' => 'متجر', 'logo_path' => 'uploads/store_logo/logo.webp'])
        ->assertOk()
        ->assertJsonPath('data.logo_url', CLOUDINARY_PREFIX.'f_webp,q_auto/smartlife-test/uploads/store_logo/logo');
});

it('stores a product image as one WebP at most 1600 wide, with the sizes made on delivery', function () {
    $product = Product::factory()->create(['search_text' => '']);
    Variant::factory()->for($product)->create(['combination_key' => 'default']);

    $this->post(route('admin.products.images.store', $product), [
        'images' => [UploadedFile::fake()->image('phone.jpg', 2400, 1200)],
    ], ['Accept' => 'application/json'])->assertCreated();

    $image = ProductImage::query()->sole();
    $publicId = 'smartlife-test/'.$image->path_base;

    expect(array_keys($this->cloudinary->assets))->toBe([$publicId])
        ->and([$image->width, $image->height])->toBe([1600, 800])
        ->and($image->original_path)->toBeNull()
        ->and(Storage::disk('public')->allFiles())->toBe([]);

    $this->getJson(route('admin.products.show', $product))
        ->assertOk()
        ->assertJsonPath('data.images.0.image.sm', CLOUDINARY_PREFIX.'f_webp,q_auto,c_limit,w_320/'.$publicId)
        ->assertJsonPath('data.images.0.image.lg', CLOUDINARY_PREFIX.'f_webp,q_auto,c_limit,w_1600/'.$publicId)
        ->assertJsonPath('data.images.0.image.width', 1600);
});

it('gives a duplicated product its own copies, so deleting the copy keeps the original', function () {
    $product = Product::factory()->create(['search_text' => '']);
    Variant::factory()->for($product)->create(['combination_key' => 'default']);
    $this->post(route('admin.products.images.store', $product), ['images' => [UploadedFile::fake()->image('a.jpg', 800, 800)]], ['Accept' => 'application/json'])->assertCreated();
    $original = 'smartlife-test/'.ProductImage::query()->sole()->path_base;

    $copyId = $this->postJson(route('admin.products.duplicate', $product))->assertCreated()->json('data.id');
    $copy = 'smartlife-test/'.ProductImage::query()->where('product_id', $copyId)->sole()->path_base;

    expect($this->cloudinary->assets[$copy])->toBe(CLOUDINARY_PREFIX.$original.'.webp');

    $this->deleteJson(route('admin.products.destroy', $copyId))->assertNoContent();

    expect($this->cloudinary->destroyed)->toBe([$copy])
        ->and($this->cloudinary->assets)->toHaveKey($original);
});

it('keeps editor images from Cloudinary and drops those from elsewhere', function () {
    $clean = app(HtmlSanitizer::class)->clean(
        '<p><img src="'.CLOUDINARY_PREFIX.'f_webp,q_auto/smartlife-test/uploads/editor/a" alt="a"><img src="https://evil.example/x.png" alt="b"></p>'
    );

    expect($clean)->toContain('src="'.CLOUDINARY_PREFIX.'f_webp,q_auto/smartlife-test/uploads/editor/a"')
        ->not->toContain('evil.example');
});

it('pushes the local images to Cloudinary under the same keys', function () {
    Storage::disk('public')->put('uploads/brand/logo.webp', 'logo-webp');
    $image = ProductImage::factory()->create(['path_base' => 'products/1/abc', 'original_path' => null]);
    Storage::disk('public')->put('products/1/abc-lg.webp', 'large-webp');
    Storage::disk('public')->put('products/1/abc-sm.webp', 'small-webp');

    $this->artisan('media:push-to-cloudinary')->assertSuccessful();

    expect($this->cloudinary->assets)->toBe([
        'smartlife-test/uploads/brand/logo' => 'logo-webp',
        'smartlife-test/products/1/abc' => 'large-webp',
    ]);
});
