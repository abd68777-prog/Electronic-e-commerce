<?php

use App\Models\Banner;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Page;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $this->withHeader('Accept-Language', '');
    Storage::fake('public');
});

function contentPanel(string $type = 'staff'): User
{
    app('auth')->forgetGuards();
    $admin = User::query()->where('type', $type)->first() ?? User::factory()->{$type}()->create();
    test()->withToken($admin->createToken('admin', ['admin'])->plainTextToken);

    return $admin;
}

function bannerUpload(string $purpose = 'banner'): string
{
    $path = "uploads/{$purpose}/".fake()->uuid().'.webp';
    Storage::disk('public')->put($path, 'webp');

    return $path;
}

/**
 * @return array<string, string>
 */
function bannerImages(): array
{
    return ['image_desktop_ar' => bannerUpload(), 'image_mobile_ar' => bannerUpload()];
}

describe('banners', function () {
    it('creates a banner at the end with its image URLs', function () {
        contentPanel();
        Banner::factory()->create(['sort' => 4]);
        $images = bannerImages();

        $this->postJson(route('admin.banners.store'), [...$images, 'link_type' => 'url', 'link_target' => 'https://example.com/offer'])
            ->assertCreated()
            ->assertJsonPath('data.sort', 5)
            ->assertJsonPath('data.is_active', true)
            ->assertJsonPath('data.link_type', 'url')
            ->assertJsonPath('data.link_target', 'https://example.com/offer')
            ->assertJsonPath('data.image_mobile_ar', $images['image_mobile_ar'])
            ->assertJsonPath('data.images.desktop_ar.lg', Storage::disk('public')->url($images['image_desktop_ar']))
            ->assertJsonPath('data.images.desktop_en', null);
    });

    it('requires both Arabic images, uploaded as banners', function (array $input, string $field) {
        contentPanel();

        $this->postJson(route('admin.banners.store'), $input)
            ->assertUnprocessable()
            ->assertJsonValidationErrors([$field], 'details');
    })->with([
        'no mobile image' => [fn () => ['image_desktop_ar' => bannerUpload()], 'image_mobile_ar'],
        'a file never uploaded' => [fn () => ['image_desktop_ar' => 'uploads/banner/missing.webp', 'image_mobile_ar' => bannerUpload()], 'image_desktop_ar'],
        'another purpose' => [fn () => ['image_desktop_ar' => bannerUpload('category'), 'image_mobile_ar' => bannerUpload()], 'image_desktop_ar'],
        'a path outside uploads' => [fn () => ['image_desktop_ar' => 'uploads/banner/../../.env', 'image_mobile_ar' => bannerUpload()], 'image_desktop_ar'],
    ]);

    it('checks the link target against its type', function (string $type, mixed $target) {
        contentPanel();

        $this->postJson(route('admin.banners.store'), [...bannerImages(), 'link_type' => $type, 'link_target' => $target])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['link_target'], 'details');
    })->with([
        'a missing product' => ['product', 999999],
        'a missing category' => ['category', 999999],
        'a missing brand' => ['brand', 999999],
        'a plain http link' => ['url', 'http://example.com'],
        'no target' => ['product', null],
    ]);

    it('links to an existing product, category or brand', function (string $type) {
        contentPanel();
        $id = match ($type) {
            'product' => Product::factory()->create()->id,
            'category' => Category::factory()->create()->id,
            'brand' => Brand::factory()->create()->id,
        };

        $this->postJson(route('admin.banners.store'), [...bannerImages(), 'link_type' => $type, 'link_target' => $id])
            ->assertCreated()
            ->assertJsonPath('data.link_target', (string) $id);
    })->with(['product', 'category', 'brand']);

    it('clears the target when the link becomes none', function () {
        contentPanel();
        $banner = Banner::factory()->create(['link_type' => 'url', 'link_target' => 'https://example.com']);

        $this->patchJson(route('admin.banners.update', $banner), ['link_type' => 'none', 'link_target' => 'https://ignored.example'])
            ->assertOk()
            ->assertJsonPath('data.link_type', 'none')
            ->assertJsonPath('data.link_target', null);
    });

    it('changes the target alone against the current type', function () {
        contentPanel();
        $banner = Banner::factory()->create(['link_type' => 'brand', 'link_target' => (string) Brand::factory()->create()->id]);

        $this->patchJson(route('admin.banners.update', $banner), ['link_target' => 999999])->assertUnprocessable();
        $this->patchJson(route('admin.banners.update', $banner), ['is_active' => false])->assertOk()->assertJsonPath('data.is_active', false);
    });

    it('deletes a replaced image unless another banner uses it', function () {
        contentPanel();
        $shared = bannerUpload();
        $own = bannerUpload();
        $banner = Banner::factory()->create(['image_desktop_ar' => $shared, 'image_mobile_ar' => $own]);
        Banner::factory()->create(['image_desktop_ar' => $shared]);

        $this->patchJson(route('admin.banners.update', $banner), bannerImages())->assertOk();

        Storage::disk('public')->assertExists($shared);
        Storage::disk('public')->assertMissing($own);
    });

    it('deletes a banner with its unused images', function () {
        contentPanel();
        $images = bannerImages();
        $banner = Banner::factory()->create($images);

        $this->deleteJson(route('admin.banners.destroy', $banner))->assertNoContent();

        expect(Banner::find($banner->id))->toBeNull();
        Storage::disk('public')->assertMissing($images['image_desktop_ar']);
        Storage::disk('public')->assertMissing($images['image_mobile_ar']);
    });

    it('sorts the banners and the store shows them in that order', function () {
        contentPanel();
        [$first, $second] = Banner::factory()->count(2)->sequence(['sort' => 1], ['sort' => 2])->create();

        $this->putJson(route('admin.banners.sort'), ['ids' => [$second->id, $first->id]])->assertNoContent();

        $this->getJson(route('admin.banners.index'))->assertJsonPath('data.0.id', $second->id);
        app('auth')->forgetGuards();
        $this->withToken('')->getJson('/api/v1/home')->assertJsonPath('data.banners.0.id', $second->id);
    });
});

describe('pages', function () {
    it('lists the four pages, default titles for those not saved yet', function () {
        contentPanel();

        $this->getJson(route('admin.pages.index'))
            ->assertOk()
            ->assertJsonCount(4, 'data')
            ->assertJsonPath('data.*.key', ['about', 'contact', 'warranty', 'terms'])
            ->assertJsonPath('data.0.title_ar', 'من نحن');
    });

    it('saves a page without its scripts and the store shows it', function () {
        contentPanel();

        $this->putJson(route('admin.pages.update', 'about'), [
            'title_ar' => 'من نحن', 'title_en' => 'About', 'content_ar' => '<p>متجرنا</p><script>alert(1)</script>', 'seo_title_ar' => 'عن سمارت لايف',
        ])
            ->assertOk()
            ->assertJsonPath('data.key', 'about')
            ->assertJsonPath('data.content_ar', '<p>متجرنا</p>')
            ->assertJsonPath('data.seo_title_ar', 'عن سمارت لايف');

        expect(Page::query()->where('key', 'about')->value('content_ar'))->not->toContain('script');
        $this->getJson('/api/v1/pages/about')->assertJsonPath('data.content_html', '<p>متجرنا</p>');
        $this->getJson(route('admin.pages.show', 'about'))->assertJsonPath('data.title_en', 'About');
    });

    it('requires the Arabic title and content', function () {
        contentPanel();

        $this->putJson(route('admin.pages.update', 'terms'), [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['title_ar', 'content_ar'], 'details');
    });

    it('does not know other keys', function () {
        contentPanel();

        $this->getJson('/api/v1/admin/pages/privacy')->assertNotFound();
        $this->putJson('/api/v1/admin/pages/privacy', ['title_ar' => 'x', 'content_ar' => 'y'])->assertNotFound();
    });
});

it('refuses a store token', function () {
    $this->withToken(User::factory()->customer()->create()->createToken('store', ['store'])->plainTextToken)
        ->getJson(route('admin.banners.index'))
        ->assertForbidden();
});
