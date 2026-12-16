<?php

use App\Enums\PageKey;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Page;
use App\Models\Product;
use App\Services\SettingsService;
use Illuminate\Support\Arr;

beforeEach(function () {
    $this->withHeader('Accept-Language', '');
});

describe('pages', function () {
    beforeEach(function () {
        Page::factory()->create([
            'key' => PageKey::About,
            'title_ar' => 'من نحن',
            'title_en' => 'About us',
            'content_ar' => '<p>نحن متجر</p>',
            'content_en' => null,
            'seo_title_ar' => 'عن المتجر',
            'show_updated_at' => false,
        ]);
    });

    it('returns the page in Arabic', function () {
        $this->getJson('/api/v1/pages/about')
            ->assertOk()
            ->assertExactJson(['data' => [
                'key' => 'about',
                'title' => 'من نحن',
                'content_html' => '<p>نحن متجر</p>',
                'image' => null,
                'updated_at' => null,
                'seo' => ['title' => 'عن المتجر', 'description' => null],
            ]]);
    });

    it('returns English when it exists and falls back to Arabic', function () {
        $this->withHeader('Accept-Language', 'en')
            ->getJson('/api/v1/pages/about')
            ->assertJsonPath('data.title', 'About us')
            ->assertJsonPath('data.content_html', '<p>نحن متجر</p>')
            ->assertJsonPath('data.seo.title', 'عن المتجر');
    });

    it('does not find a page that is hidden, empty or not edited yet', function () {
        Page::factory()->create(['key' => PageKey::Warranty, 'content_ar' => '<p>&nbsp;</p>']);
        $this->getJson('/api/v1/pages/warranty')->assertNotFound();
        $this->getJson('/api/v1/pages/terms')->assertNotFound();

        Page::query()->where('key', 'about')->update(['is_visible' => false]);
        $this->getJson('/api/v1/pages/about')->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');
    });

    it('returns 404 for an unknown key', function () {
        $this->getJson('/api/v1/pages/xyz')->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');
    });
});

describe('public settings', function () {
    beforeEach(function () {
        $settings = app(SettingsService::class);
        $settings->set(SettingsService::STORE, [
            'name_ar' => 'سمارت لايف',
            'name_en' => 'Smart Life',
            'logo_path' => 'uploads/store_logo/logo.webp',
            'whatsapp' => '963900000000',
            'phone' => null,
            'address_ar' => 'دمشق',
            'address_en' => null,
            'map' => ['lat' => 33.5, 'lng' => 36.3],
            'email' => 'info@smartlife.test',
            'social' => ['facebook' => 'https://facebook.com/smartlife', 'instagram' => ''],
        ]);
        $settings->set(SettingsService::PAYMENT_METHODS, ['cod' => true, 'shamcash' => true]);
        $settings->set(SettingsService::SHAMCASH, ['account_number' => '5550001112', 'account_name' => 'Smart Life LLC', 'qr_path' => 'uploads/shamcash_qr/qr.webp']);
    });

    it('returns the store details in the request language', function () {
        $data = $this->withHeader('Accept-Language', 'en')->getJson('/api/v1/settings/public')->assertOk()->json('data');

        expect($data['store'])->toMatchArray([
            'name' => 'Smart Life',
            'whatsapp' => '963900000000',
            'phone' => null,
            'address' => 'دمشق',
            'email' => 'info@smartlife.test',
            'map' => ['lat' => 33.5, 'lng' => 36.3],
            'social' => ['facebook' => 'https://facebook.com/smartlife'],
        ])
            ->and($data['store']['logo']['md'])->toEndWith('uploads/store_logo/logo.webp')
            ->and($data['payment_methods'])->toBe(['cod', 'shamcash']);
    });

    it('never shows the ShamCash account', function () {
        expect($this->getJson('/api/v1/settings/public')->getContent())
            ->not->toContain('5550001112')
            ->not->toContain('Smart Life LLC')
            ->not->toContain('qr.webp');
    });

    it('hides ShamCash as soon as it is turned off', function () {
        $this->getJson('/api/v1/settings/public')->assertJsonPath('data.payment_methods', ['cod', 'shamcash']);

        app(SettingsService::class)->set(SettingsService::PAYMENT_METHODS, ['cod' => true, 'shamcash' => false]);

        $this->getJson('/api/v1/settings/public')->assertJsonPath('data.payment_methods', ['cod']);
    });
});

describe('sitemap', function () {
    it('lists visible products, categories, brands and the pages only', function () {
        $hidden = Category::factory()->create(['is_visible' => false]);
        $hiddenChild = Category::factory()->create(['parent_id' => $hidden->id]);
        $category = Category::factory()->create();
        $brand = Brand::factory()->create();
        Brand::factory()->create(['is_visible' => false]);

        $product = Product::factory()->published()->create(['category_id' => $category->id, 'brand_id' => $brand->id]);
        $draft = Product::factory()->create(['category_id' => $category->id]);
        $inHidden = Product::factory()->published()->create(['category_id' => $hiddenChild->id]);
        Page::factory()->create(['key' => PageKey::About]);

        $data = $this->getJson('/api/v1/sitemap')->assertOk()->json('data');

        expect(Arr::pluck($data['products'], 'slug'))->toBe([$product->slug])
            ->and(Arr::pluck($data['categories'], 'slug'))->toBe([$category->slug])
            ->and(Arr::pluck($data['brands'], 'slug'))->toBe([$brand->slug])
            ->and(Arr::pluck($data['pages'], 'slug'))->toBe(['about'])
            ->and($data['products'][0]['updated_at'])->toBe($product->fresh()->updated_at->toIso8601ZuluString())
            ->and(json_encode($data))->not->toContain($draft->slug)->not->toContain($inHidden->slug);
    });
});
