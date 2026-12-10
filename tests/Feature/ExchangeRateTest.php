<?php

use App\Jobs\RevalidateStorefront;
use App\Models\AdminNotification;
use App\Models\AuditLog;
use App\Models\Cart;
use App\Models\Category;
use App\Models\ExchangeRate;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Models\Variant;
use App\Services\ExchangeRateService;
use App\Services\SettingsService;
use App\Services\Storefront\RevalidateBuffer;
use App\Support\Money;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Smartlife\Locations\Models\District;
use Smartlife\Locations\Models\Governorate;

beforeEach(function () {
    $this->withHeader('Accept-Language', '');
    config(['smartlife.exchange_rate.key' => 'test-key']);
});

/**
 * Fakes SP Today with a USD sell rate in Damascus.
 */
function fakeSpToday(string|int $sell, string $unit = 'new', int $status = 200): void
{
    Http::fake(['api-v2.sp-today.com/*' => Http::response([
        'ok' => true,
        'data' => [
            'unit' => $unit,
            'updated_at' => '2026-12-10T08:00:00Z',
            'currencies' => [
                ['code' => 'EUR', 'updated_at' => '2026-12-10T08:00:00Z', 'cities' => ['damascus' => ['sell' => 170, 'buy' => 168]]],
                ['code' => 'USD', 'updated_at' => '2026-12-10T08:00:00Z', 'cities' => ['damascus' => ['sell' => $sell, 'buy' => 150], 'aleppo' => ['sell' => 999]]],
            ],
        ],
    ], $status)]);
}

/**
 * The store's current rate, as a saved SP Today reading.
 */
function useRate(string $rate): void
{
    ExchangeRate::query()->create(['rate' => $rate, 'checked_at' => now()]);
    cache()->forget(ExchangeRateService::CACHE_KEY);
    app()->forgetScopedInstances();
}

function ratePanel(string $type = 'owner'): User
{
    app('auth')->forgetGuards();
    $admin = User::factory()->{$type}()->create();
    test()->withToken($admin->createToken('admin', ['admin'])->plainTextToken);

    return $admin;
}

it('converts to new pounds rounding up to 10', function (string $usd, string $syp) {
    expect(Money::toSyp($usd, '155.00'))->toBe($syp);
})->with([
    'a quarter dollar amount' => ['2.75', '430'],
    'an exact multiple stays' => ['100.00', '15500'],
    'one cent above rounds up' => ['100.01', '15510'],
    'zero' => ['0.00', '0'],
]);

it('reads the Damascus USD sell rate, converts old pounds to new ones and revalidates the store', function () {
    config(['smartlife.revalidate.url' => 'https://store.test/api/revalidate']);
    Queue::fake([RevalidateStorefront::class]);
    fakeSpToday(15550, 'old');

    $this->artisan('exchange-rate:fetch')->assertSuccessful();

    expect(ExchangeRate::query()->sole()->rate)->toBe('155.50')
        ->and(app(ExchangeRateService::class)->rate())->toBe('155.50');
    Http::assertSent(fn (Request $request) => $request->header('X-API-Key') === ['test-key']);
    // The command's process flushes this when it ends (AppServiceProvider).
    app(RevalidateBuffer::class)->flush();
    Queue::assertPushed(RevalidateStorefront::class, fn (RevalidateStorefront $job) => in_array('exchange-rate', $job->tags, true));
});

it('only marks the reading as checked when the rate is unchanged', function () {
    useRate('155.00');
    ExchangeRate::query()->update(['checked_at' => now()->subHour()]);
    fakeSpToday(155);

    expect(app(ExchangeRateService::class)->fetch())->toBeFalse()
        ->and(ExchangeRate::query()->count())->toBe(1)
        ->and(ExchangeRate::query()->sole()->checked_at->gt(now()->subMinute()))->toBeTrue();
});

it('keeps the rate in use when SP Today cannot be read', function (Closure $setup) {
    useRate('155.00');
    $setup();

    $this->artisan('exchange-rate:fetch')->assertSuccessful();

    expect(ExchangeRate::query()->count())->toBe(1)
        ->and(app(ExchangeRateService::class)->rate())->toBe('155.00');
})->with([
    'no key' => [fn () => config(['smartlife.exchange_rate.key' => null])],
    'a server error' => [fn () => fakeSpToday(160, 'new', 500)],
    'an unknown unit' => [fn () => fakeSpToday(160, 'thousands')],
    'an unlikely rate' => [fn () => fakeSpToday(0)],
]);

it('refuses a jump above 25%, notifies the owner only, and applies it when the owner refreshes', function () {
    useRate('155.00');
    fakeSpToday(200);

    $this->artisan('exchange-rate:fetch')->assertSuccessful();
    $this->artisan('exchange-rate:fetch')->assertSuccessful();

    expect(app(ExchangeRateService::class)->rate())->toBe('155.00')
        ->and(AdminNotification::query()->where('type', 'exchange_rate.rejected')->count())->toBe(1);

    ratePanel('staff');
    $this->getJson(route('admin.notifications.index'))->assertOk()->assertJsonPath('meta.unread_count', 0);

    ratePanel('owner');
    $this->getJson(route('admin.notifications.index'))->assertOk()->assertJsonPath('data.0.type', 'exchange_rate.rejected');
    $this->postJson(route('admin.settings.exchange-rate.refresh'))
        ->assertOk()
        ->assertJsonPath('data.rate', '200.00')
        ->assertJsonPath('data.source', 'sp_today');

    expect(AuditLog::query()->where('action', 'settings.exchange_rate_refreshed')->sole()->after)->toBe(['rate' => '200.00']);
});

it('answers 502 when the owner refreshes and SP Today is down', function () {
    ratePanel('owner');
    fakeSpToday(155, 'new', 500);

    $this->postJson(route('admin.settings.exchange-rate.refresh'))
        ->assertStatus(502)
        ->assertJsonPath('code', 'EXCHANGE_RATE_UNAVAILABLE');
});

it('notifies the owner once when SP Today has not been read for a day', function () {
    useRate('155.00');
    ExchangeRate::query()->update(['checked_at' => now()->subHours(25)]);
    config(['smartlife.exchange_rate.key' => null]);

    $this->artisan('exchange-rate:fetch')->assertSuccessful();
    $this->artisan('exchange-rate:fetch')->assertSuccessful();

    expect(AdminNotification::query()->where('type', 'exchange_rate.stale')->count())->toBe(1);
});

it('lets the owner add a margin or set a manual rate, audited', function () {
    useRate('150.00');
    ratePanel('owner');

    $this->putJson(route('admin.settings.exchange-rate.update'), ['mode' => 'auto', 'margin_pct' => '2'])
        ->assertOk()
        ->assertJsonPath('data.rate', '153.00')
        ->assertJsonPath('data.margin_pct', '2.00')
        ->assertJsonPath('data.sp_today.rate', '150.00')
        ->assertJsonPath('data.is_stale', false);

    $this->putJson(route('admin.settings.exchange-rate.update'), ['mode' => 'manual', 'manual_rate' => '160.5'])
        ->assertOk()
        ->assertJsonPath('data.rate', '160.50')
        ->assertJsonPath('data.source', 'manual');

    expect(AuditLog::query()->where('action', 'settings.exchange_rate_updated')->count())->toBe(2);
    $this->getJson('/api/v1/settings/public')->assertJsonPath('data.currency.exchange_rate', '160.50');
});

it('validates the settings and keeps them from staff', function () {
    ratePanel('owner');
    $this->putJson(route('admin.settings.exchange-rate.update'), ['mode' => 'manual'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('manual_rate', 'details');
    $this->putJson(route('admin.settings.exchange-rate.update'), ['mode' => 'auto', 'margin_pct' => '25'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('margin_pct', 'details');

    ratePanel('staff');
    $this->getJson(route('admin.settings.exchange-rate'))->assertForbidden();
});

describe('store prices', function () {
    beforeEach(function () {
        $category = Category::factory()->create(['slug' => 'phones', 'wholesale_discount_pct' => null]);
        $product = Product::factory()->published()->create(['category_id' => $category->id, 'slug' => 'galaxy']);
        $product->variants()->update(['retail_price' => '100.00', 'compare_at_price' => '120.00', 'wholesale_price' => '80.00']);
        $product->forceFill(['display_retail_price' => '100.00', 'display_compare_at_price' => '120.00', 'display_wholesale_price' => '80.00'])->save();
    });

    it('adds the pound price next to each retail price', function () {
        useRate('155.00');

        $this->getJson('/api/v1/categories/phones/products')
            ->assertOk()
            ->assertJsonPath('data.0.price', '100.00')
            ->assertJsonPath('data.0.price_syp', '15500')
            ->assertJsonPath('data.0.compare_at_price_syp', '18600');

        $response = $this->getJson('/api/v1/products/galaxy')
            ->assertOk()
            ->assertJsonPath('data.variants.0.price_syp', '15500');

        expect($response->getContent())->not->toContain('12400')
            ->and($response->getContent())->not->toContain('wholesale');

        $this->getJson('/api/v1/settings/public')
            ->assertJsonPath('data.currency.exchange_rate', '155.00')
            ->assertJsonPath('data.currency.syp_step', 10);
    });

    it('shows the wholesale price in pounds to an approved trader only', function () {
        useRate('155.00');
        $this->withToken(User::factory()->trader()->create()->createToken('store', ['store'])->plainTextToken);

        $this->getJson('/api/v1/categories/phones/products')
            ->assertOk()
            ->assertJsonPath('data.0.price_type', 'wholesale')
            ->assertJsonPath('data.0.price_syp', '12400');
    });

    it('has no pound price before any rate is known', function () {
        $this->getJson('/api/v1/categories/phones/products')
            ->assertOk()
            ->assertJsonPath('data.0.price', '100.00')
            ->assertJsonPath('data.0.price_syp', null);
    });
});

it('keeps the rate of the moment the order is placed', function () {
    useRate('155.00');
    app(SettingsService::class)->set(SettingsService::PAYMENT_METHODS, ['cod' => true, 'shamcash' => false]);
    $governorate = Governorate::factory()->create();
    $district = District::factory()->create(['governorate_id' => $governorate->id]);
    $user = User::factory()->customer()->create();
    $product = Product::factory()->create(['is_visible' => true, 'is_publishable' => true]);
    $variant = Variant::factory()->for($product)->create(['retail_price' => '2.75']);
    Cart::query()->create(['user_id' => $user->id])->items()->create(['variant_id' => $variant->id, 'qty' => 3]);
    $this->withToken($user->createToken('store', ['store'])->plainTextToken);

    $quote = $this->postJson('/api/v1/checkout/quote', ['governorate_id' => $governorate->id, 'payment_method' => 'cod'])
        ->assertOk()
        ->assertJsonPath('data.lines.0.unit_price_syp', '430')
        ->assertJsonPath('data.lines.0.line_total_syp', '1280')
        ->assertJsonPath('data.subtotal_syp', '1280')
        ->assertJsonPath('data.discount_total_syp', '0')
        ->assertJsonPath('data.total_syp', '1280')
        ->assertJsonPath('data.exchange_rate', '155.00');

    $number = $this->postJson('/api/v1/orders', [
        'idempotency_key' => (string) Str::uuid(),
        'payment_method' => 'cod',
        'customer_name' => 'سامر',
        'customer_phone' => '0944 123 456',
        'governorate_id' => $governorate->id,
        'district_id' => $district->id,
        'address_line' => 'شارع الجلاء',
        'lat' => 33.5138,
        'lng' => 36.2765,
        'quote_hash' => $quote->json('data.quote_hash'),
    ])->assertCreated()->assertJsonPath('data.total_syp', '1280')->json('data.number');

    useRate('170.00');

    expect(Order::query()->sole()->exchange_rate)->toBe('155.00');
    $this->getJson("/api/v1/orders/{$number}")
        ->assertOk()
        ->assertJsonPath('data.exchange_rate', '155.00')
        ->assertJsonPath('data.items.0.unit_price_syp', '430')
        ->assertJsonPath('data.total_syp', '1280');
    $this->getJson('/api/v1/orders')->assertJsonPath('data.0.total_syp', '1280');
});
