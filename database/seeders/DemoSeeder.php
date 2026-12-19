<?php

namespace Database\Seeders;

use App\Enums\CouponScope;
use App\Enums\OptionDisplay;
use App\Enums\TraderSource;
use App\Enums\TraderStatus;
use App\Enums\UserStatus;
use App\Enums\UserType;
use App\Enums\VariantStatus;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Coupon;
use App\Models\OptionType;
use App\Models\OptionValue;
use App\Models\Product;
use App\Models\User;
use App\Models\Variant;
use App\Services\Media\DemoProductImages;
use App\Services\ProductDisplayService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Smartlife\Locations\Models\Governorate;

/**
 * Demo catalog, users and a coupon for local development and staging. Never runs in
 * production (see DatabaseSeeder). Skips itself when demo data is already present.
 */
class DemoSeeder extends Seeder
{
    public const PASSWORD = 'password';

    /** @var array<string, OptionValue> */
    private array $values = [];

    public function run(): void
    {
        if (Brand::query()->where('slug', 'apple')->exists()) {
            $this->command?->info('Demo data already present; skipped.');

            return;
        }

        DB::transaction(function (): void {
            $optionTypes = $this->seedOptions();
            $categories = $this->seedCategories();
            $brands = $this->seedBrands();
            $this->seedProducts($optionTypes, $categories, $brands);
            $this->seedUsers();

            Coupon::create([
                'code' => 'WELCOME10',
                'pct' => '10.00',
                'once_per_customer' => true,
                'scope' => CouponScope::All,
                'is_active' => true,
            ]);
        });

        $this->writeImageFiles();
    }

    /**
     * @return array<string, OptionType>
     */
    private function seedOptions(): array
    {
        $definitions = [
            'color' => ['اللون', 'Color', OptionDisplay::Swatch, [
                'black' => ['أسود', 'Black', '#000000'],
                'white' => ['أبيض', 'White', '#FFFFFF'],
                'titanium' => ['أزرق تيتانيوم', 'Blue Titanium', '#4A5D6E'],
            ]],
            'capacity' => ['السعة', 'Capacity', OptionDisplay::Button, [
                '128' => ['128GB', '128GB', null],
                '256' => ['256GB', '256GB', null],
                '512' => ['512GB', '512GB', null],
            ]],
            'size' => ['المقاس', 'Size', OptionDisplay::Button, [
                '43' => ['43 إنش', '43 inch', null],
                '55' => ['55 إنش', '55 inch', null],
            ]],
            'resolution' => ['الدقة', 'Resolution', OptionDisplay::Button, [
                '2mp' => ['2MP', '2MP', null],
                '4mp' => ['4MP', '4MP', null],
                '8mp' => ['8MP', '8MP', null],
            ]],
        ];

        $types = [];
        $typeSort = 0;

        foreach ($definitions as $typeKey => [$nameAr, $nameEn, $display, $values]) {
            $type = OptionType::create(['name_ar' => $nameAr, 'name_en' => $nameEn, 'display' => $display, 'has_images' => $display === OptionDisplay::Swatch, 'sort' => ++$typeSort]);
            $types[$typeKey] = $type;
            $valueSort = 0;

            foreach ($values as $valueKey => [$valueAr, $valueEn, $hex]) {
                $this->values[$typeKey.'.'.$valueKey] = $type->values()->create([
                    'name_ar' => $valueAr,
                    'name_en' => $valueEn,
                    'color_hex' => $hex,
                    'sort' => ++$valueSort,
                ]);
            }
        }

        return $types;
    }

    /**
     * @return array<string, Category>
     */
    private function seedCategories(): array
    {
        $mobiles = Category::create([
            'name_ar' => 'موبايلات', 'name_en' => 'Mobiles', 'slug' => 'mobiles', 'sort' => 1,
            'wholesale_discount_pct' => '5.00', 'wholesale_min_qty' => 3,
        ]);

        return [
            'mobiles' => $mobiles,
            'iphone' => Category::create(['parent_id' => $mobiles->id, 'name_ar' => 'آيفون', 'name_en' => 'iPhone', 'slug' => 'iphone', 'sort' => 1]),
            'samsung' => Category::create(['parent_id' => $mobiles->id, 'name_ar' => 'سامسونج', 'name_en' => 'Samsung', 'slug' => 'samsung-phones', 'sort' => 2]),
            'accessories' => Category::create(['name_ar' => 'إكسسوارات', 'name_en' => 'Accessories', 'slug' => 'accessories', 'sort' => 2, 'wholesale_min_qty' => 20]),
            'cameras' => Category::create(['name_ar' => 'كاميرات', 'name_en' => 'Cameras', 'slug' => 'cameras', 'sort' => 3]),
        ];
    }

    /**
     * @return array<string, Brand>
     */
    private function seedBrands(): array
    {
        return [
            'apple' => Brand::create(['name_ar' => 'أبل', 'name_en' => 'Apple', 'slug' => 'apple', 'sort' => 1]),
            'samsung' => Brand::create(['name_ar' => 'سامسونج', 'name_en' => 'Samsung', 'slug' => 'samsung', 'sort' => 2]),
            'hikvision' => Brand::create(['name_ar' => 'هيكفيجن', 'name_en' => 'Hikvision', 'slug' => 'hikvision', 'sort' => 3]),
        ];
    }

    /**
     * @param  array<string, OptionType>  $types
     * @param  array<string, Category>  $categories
     * @param  array<string, Brand>  $brands
     */
    private function seedProducts(array $types, array $categories, array $brands): void
    {
        $products = [
            [
                'name' => ['آيفون 15 برو', 'iPhone 15 Pro'], 'model' => 'A3102', 'category' => 'iphone', 'brand' => 'apple',
                'featured' => true, 'options' => ['color', 'capacity'],
                'variants' => [
                    [['color.black', 'capacity.128'], '1000.00', '960.00'],
                    [['color.black', 'capacity.256'], '1100.00', '1050.00'],
                    [['color.titanium', 'capacity.128'], '1020.00', null],
                    [['color.titanium', 'capacity.256'], '1120.00', null],
                ],
            ],
            [
                'name' => ['آيفون 14', 'iPhone 14'], 'model' => 'A2882', 'category' => 'iphone', 'brand' => 'apple',
                'options' => ['color'],
                'variants' => [
                    [['color.black'], '700.00', null],
                    [['color.white'], '700.00', null],
                ],
            ],
            [
                'name' => ['سامسونج جالكسي S24 ألترا', 'Samsung Galaxy S24 Ultra'], 'model' => 'SM-S928B', 'category' => 'samsung', 'brand' => 'samsung',
                'featured' => true, 'options' => ['capacity'],
                'variants' => [
                    [['capacity.256'], '1150.00', '1090.00', '1300.00'],
                    [['capacity.512'], '1300.00', '1240.00', '1450.00'],
                ],
            ],
            [
                'name' => ['سامسونج جالكسي A55', 'Samsung Galaxy A55'], 'model' => 'SM-A556E', 'category' => 'samsung', 'brand' => 'samsung',
                'options' => ['color'],
                'variants' => [
                    [['color.black'], '420.00', null, null, false],
                    [['color.white'], '420.00', null, null, false],
                ],
            ],
            [
                'name' => ['كاميرا هيكفيجن IP خارجية', 'Hikvision Outdoor IP Camera'], 'model' => 'DS-2CD1043G2', 'category' => 'cameras', 'brand' => 'hikvision',
                'featured' => true, 'options' => ['resolution'],
                'variants' => [
                    [['resolution.2mp'], '45.00', '40.00'],
                    [['resolution.4mp'], '65.00', '58.00'],
                    [['resolution.8mp'], '110.00', '99.00'],
                ],
            ],
            [
                'name' => ['كاميرا هيكفيجن قبة داخلية', 'Hikvision Indoor Dome Camera'], 'model' => 'DS-2CE76D0T', 'category' => 'cameras', 'brand' => 'hikvision',
                'options' => ['resolution'],
                'variants' => [
                    [['resolution.2mp'], '18.50', null],
                    [['resolution.4mp'], '27.00', null],
                ],
            ],
            [
                'name' => ['شاشة مراقبة هيكفيجن', 'Hikvision Monitoring Display'], 'model' => 'DS-D5043QE', 'category' => 'cameras', 'brand' => 'hikvision',
                'options' => ['size'],
                'variants' => [
                    [['size.43'], '320.00', null],
                    [['size.55'], '450.00', null],
                ],
            ],
            [
                'name' => ['شاحن أبل 20 واط', 'Apple 20W Charger'], 'model' => 'MHJA3', 'category' => 'accessories', 'brand' => 'apple',
                'wholesale_excluded' => true,
                'variants' => [[[], '19.75', null]],
            ],
            [
                'name' => ['سماعات سامسونج جالكسي بادز', 'Samsung Galaxy Buds'], 'model' => 'SM-R400N', 'category' => 'accessories', 'brand' => 'samsung',
                'options' => ['color'],
                'variants' => [
                    [['color.black'], '89.00', '80.00'],
                    [['color.white'], '89.00', '80.00'],
                ],
            ],
            [
                'name' => ['كبل USB-C', 'USB-C Cable'], 'model' => null, 'category' => 'accessories', 'brand' => null,
                'variants' => [[[], '4.50', null, null, false]],
            ],
        ];

        foreach ($products as $index => $spec) {
            $this->createProduct($spec, $index, $types, $categories, $brands);
        }
    }

    /**
     * @param  array<string, mixed>  $spec
     * @param  array<string, OptionType>  $types
     * @param  array<string, Category>  $categories
     * @param  array<string, Brand>  $brands
     */
    private function createProduct(array $spec, int $index, array $types, array $categories, array $brands): void
    {
        [$nameAr, $nameEn] = $spec['name'];

        $product = Product::create([
            'category_id' => $categories[$spec['category']]->id,
            'brand_id' => $spec['brand'] ? $brands[$spec['brand']]->id : null,
            'name_ar' => $nameAr,
            'name_en' => $nameEn,
            'slug' => str($nameEn)->slug()->toString(),
            'model_number' => $spec['model'],
            'description_ar' => '<p>'.$nameAr.' — منتج تجريبي.</p>',
            'description_en' => '<p>'.$nameEn.' — demo product.</p>',
            'warranty_ar' => 'سنة',
            'warranty_en' => 'One year',
            'is_featured' => $spec['featured'] ?? false,
            'featured_sort' => $index,
            'is_visible' => true,
            'wholesale_excluded' => $spec['wholesale_excluded'] ?? false,
            'search_text' => '',
        ]);

        foreach ($spec['options'] ?? [] as $position => $typeKey) {
            $product->optionTypes()->attach($types[$typeKey]->id, ['position' => $position + 1]);
        }

        collect($spec['variants'])->each(function (array $variantSpec, int $sort) use ($product, $spec): Variant {
            [$valueKeys, $retail, $wholesale] = $variantSpec;
            $compareAt = $variantSpec[3] ?? null;
            $available = $variantSpec[4] ?? true;
            $valueIds = collect($valueKeys)->map(fn (string $key): int => $this->values[$key]->id)->sort()->values();

            $variant = $product->variants()->create([
                'combination_key' => $valueIds->isEmpty() ? 'default' : $valueIds->implode('-'),
                'retail_price' => $retail,
                'wholesale_price' => ($spec['wholesale_excluded'] ?? false) ? null : $wholesale,
                'compare_at_price' => $compareAt,
                'is_available' => $available,
                'sort' => $sort,
                'status' => VariantStatus::Active,
            ]);
            $variant->values()->attach($valueIds->all());

            return $variant;
        });

        $this->createImages($product, $spec);

        app(ProductDisplayService::class)->recompute($product);
    }

    /**
     * A general picture, then one per colour the product comes in, linked to that colour. Their
     * files are drawn after the transaction (DemoProductImages).
     *
     * @param  array<string, mixed>  $spec
     */
    private function createImages(Product $product, array $spec): void
    {
        $base = DemoProductImages::PREFIX.$product->slug;
        $size = ['width' => DemoProductImages::SIZE, 'height' => DemoProductImages::SIZE];
        $product->images()->create(['path_base' => $base, ...$size, 'sort' => 0]);

        $colours = collect($spec['variants'])
            ->flatMap(fn (array $variantSpec): array => $variantSpec[0])
            ->filter(fn (string $key): bool => str_starts_with($key, 'color.'))
            ->unique()
            ->values();

        foreach ($colours as $sort => $key) {
            $product->images()
                ->create(['path_base' => $base.'-'.str($key)->after('color.'), ...$size, 'sort' => $sort + 1])
                ->values()
                ->attach($this->values[$key]->id);
        }
    }

    /**
     * Draws the demo pictures' files on the local disk; with Cloudinary they are left out.
     */
    private function writeImageFiles(): void
    {
        $images = app(DemoProductImages::class);

        if (! $images->canWrite()) {
            $this->command?->warn('Demo pictures are drawn on the local disk only (MEDIA_DRIVER=local); skipped.');

            return;
        }

        $this->command?->info('Drew '.$images->writeAll().' demo pictures.');
    }

    private function seedUsers(): void
    {
        $governorate = Governorate::query()->orderBy('sort')->orderBy('id')->firstOrFail();

        $user = fn (string $email, string $name, UserType $type): User => User::create([
            'name' => $name,
            'email' => $email,
            'phone' => '+9639'.str_pad((string) (crc32($email) % 100000000), 8, '0', STR_PAD_LEFT),
            'password' => self::PASSWORD,
            'type' => $type,
            'status' => UserStatus::Active,
            'locale' => 'ar',
        ]);

        $user('customer@smartlife.test', 'زبون تجريبي', UserType::Customer);
        $user('staff@smartlife.test', 'موظف تجريبي', UserType::Staff);

        foreach ([
            'trader@smartlife.test' => ['تاجر مقبول', 'محل الحياة الذكية', TraderStatus::Approved],
            'pending-trader@smartlife.test' => ['تاجر بانتظار الموافقة', 'محل النور', TraderStatus::Pending],
        ] as $email => [$name, $shopName, $status]) {
            $user($email, $name, UserType::Trader)->traderProfile()->create([
                'shop_name' => $shopName,
                'governorate_id' => $governorate->id,
                'district_id' => $governorate->districts()->orderBy('sort')->value('id'),
                'district_other' => null,
                'address' => 'شارع تجريبي، بناء 1',
                'status' => $status,
                'source' => TraderSource::Signup,
                'submitted_at' => now(),
                'decided_at' => $status === TraderStatus::Approved ? now() : null,
            ]);
        }
    }
}
