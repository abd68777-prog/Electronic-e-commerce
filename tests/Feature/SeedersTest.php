<?php

use App\Enums\TraderStatus;
use App\Enums\UserType;
use App\Models\Brand;
use App\Models\Coupon;
use App\Models\Page;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\Setting;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoSeeder;
use Database\Seeders\ProductionSeeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('public');
    config()->set('smartlife.owner', [
        'name' => 'Store Owner',
        'email' => 'owner@smartlife.test',
        'password' => 'owner-secret',
    ]);
});

describe('ProductionSeeder', function () {
    it('creates the owner from config, the three settings and the four pages', function () {
        $this->seed(ProductionSeeder::class);

        $owner = User::firstWhere('type', UserType::Owner);

        expect($owner->email)->toBe('owner@smartlife.test')
            ->and(Hash::check('owner-secret', $owner->password))->toBeTrue()
            ->and(Setting::pluck('key')->sort()->values()->all())->toBe(['payments.methods', 'payments.shamcash', 'store.info'])
            ->and(Setting::find('payments.methods')->value)->toBe(['cod' => true, 'shamcash' => false])
            ->and(Page::pluck('key')->map->value->sort()->values()->all())->toBe(['about', 'contact', 'terms', 'warranty']);
    });

    it('does not duplicate anything or overwrite admin changes when run twice', function () {
        $this->seed(ProductionSeeder::class);
        Setting::find('payments.methods')->update(['value' => ['cod' => false, 'shamcash' => true]]);

        $this->seed(ProductionSeeder::class);

        expect(User::where('type', UserType::Owner)->count())->toBe(1)
            ->and(Setting::count())->toBe(3)
            ->and(Page::count())->toBe(4)
            ->and(Setting::find('payments.methods')->value)->toBe(['cod' => false, 'shamcash' => true]);
    });

    it('does not create an owner when one already exists', function () {
        $existing = User::factory()->owner()->create();

        $this->seed(ProductionSeeder::class);

        expect(User::where('type', UserType::Owner)->pluck('id')->all())->toBe([$existing->id]);
    });

    it('skips the owner when the owner variables are missing', function () {
        config()->set('smartlife.owner.password', null);

        $this->seed(ProductionSeeder::class);

        expect(User::where('type', UserType::Owner)->exists())->toBeFalse()
            ->and(Setting::count())->toBe(3);
    });
});

describe('DatabaseSeeder', function () {
    it('does not run the demo seeder in production', function () {
        app()->detectEnvironment(fn () => 'production');

        $this->artisan('db:seed', ['--class' => DatabaseSeeder::class, '--force' => true])->assertSuccessful();

        expect(Brand::count())->toBe(0)
            ->and(Product::count())->toBe(0)
            ->and(User::where('type', UserType::Owner)->count())->toBe(1);
    });

    it('runs the demo seeder in local', function () {
        app()->detectEnvironment(fn () => 'local');

        $this->seed(DatabaseSeeder::class);

        expect(Product::where('is_visible', true)->count())->toBe(10)
            ->and(Coupon::firstWhere('code', 'WELCOME10')->pct)->toBe('10.00')
            ->and(User::where('email', 'like', '%@smartlife.test')->where('type', '!=', UserType::Owner)->count())->toBe(4);
    });
});

describe('DemoSeeder', function () {
    it('seeds priced, published products with the required variety', function () {
        $this->seed([ProductionSeeder::class, DemoSeeder::class]);

        $products = Product::with('variants')->get();

        expect($products->every(fn (Product $product) => $product->is_publishable && $product->display_retail_price !== null))->toBeTrue()
            ->and($products->where('is_featured', true))->not->toBeEmpty()
            ->and($products->where('is_available', false))->not->toBeEmpty()
            ->and($products->where('wholesale_excluded', true))->toHaveCount(1)
            ->and($products->whereNotNull('display_compare_at_price'))->not->toBeEmpty();
    });

    it('creates an approved and a pending trader who signed up', function () {
        $this->seed([ProductionSeeder::class, DemoSeeder::class]);

        expect(User::firstWhere('email', 'trader@smartlife.test')->traderProfile->status)->toBe(TraderStatus::Approved)
            ->and(User::firstWhere('email', 'pending-trader@smartlife.test')->traderProfile->status)->toBe(TraderStatus::Pending);
    });

    it('skips itself when demo data is already present', function () {
        $this->seed([ProductionSeeder::class, DemoSeeder::class]);

        $this->seed(DemoSeeder::class);

        expect(Product::count())->toBe(10)
            ->and(Coupon::count())->toBe(1);
    });

    it('draws a picture for every demo product, and one per colour linked to it (REQ16)', function () {
        $this->seed([ProductionSeeder::class, DemoSeeder::class]);

        $iphone = Product::firstWhere('slug', 'iphone-15-pro');
        $images = $iphone->images()->with('values:id,name_en')->orderBy('sort')->get();

        expect($images->pluck('path_base')->all())->toBe(['demo/iphone-15-pro', 'demo/iphone-15-pro-black', 'demo/iphone-15-pro-titanium'])
            ->and($images->map(fn (ProductImage $image) => $image->values->pluck('name_en')->all())->all())->toBe([[], ['Black'], ['Blue Titanium']])
            ->and(ProductImage::count())->toBe(Product::count() + 8);

        foreach (ProductImage::pluck('path_base') as $pathBase) {
            foreach (['sm', 'md', 'lg'] as $size) {
                expect(Storage::disk('public')->exists("{$pathBase}-{$size}.webp"))->toBeTrue();
            }
        }

        $gallery = $this->getJson(route('store.products.show', 'iphone-15-pro'))->assertOk()->json('data.images');
        $file = str($gallery[0]['lg'])->after('/storage/')->toString();

        expect($file)->toBe('demo/iphone-15-pro-lg.webp')
            ->and(getimagesizefromstring(Storage::disk('public')->get($file))[0])->toBe(800);
    });
});

describe('demo:images', function () {
    it('draws the missing files of demo pictures seeded before (REQ16)', function () {
        $first = Product::factory()->create();
        $second = Product::factory()->create();
        ProductImage::factory()->for($first)->create(['path_base' => 'demo/placeholder']);
        ProductImage::factory()->for($second)->create(['path_base' => 'demo/placeholder']);
        ProductImage::factory()->for($second)->create(['path_base' => 'products/1/uploaded']);

        $this->artisan('demo:images')->expectsOutput('Drew 1 demo pictures.')->assertSuccessful();

        expect(Storage::disk('public')->allFiles())->toEqualCanonicalizing([
            'demo/placeholder-lg.webp', 'demo/placeholder-md.webp', 'demo/placeholder-sm.webp',
        ]);
    });
});
