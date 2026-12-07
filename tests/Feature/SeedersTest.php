<?php

use App\Enums\TraderStatus;
use App\Enums\UserType;
use App\Models\Brand;
use App\Models\Coupon;
use App\Models\Page;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoSeeder;
use Database\Seeders\ProductionSeeder;
use Illuminate\Support\Facades\Hash;

beforeEach(function () {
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
});
