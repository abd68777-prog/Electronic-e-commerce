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

it('does not spend an SP Today request while the store uses a manual rate', function () {
    fakeSpToday(160);
    app(ExchangeRateService::class)->update(['mode' => 'manual', 'manual_rate' => '142.75']);

    $this->artisan('exchange-rate:fetch')->assertSuccessful();

    Http::assertNothingSent();
    expect(app(ExchangeRateService::class)->rate())->toBe('142.75');

    app(ExchangeRateService::class)->update(['mode' => 'auto']);
    $this->artisan('exchange-rate:fetch')->assertSuccessful();
    expect(app(ExchangeRateService::class)->rate())->toBe('160.00');
});

it('refuses a jump above 10%, notifies the owner only, and applies it only when the owner confirms', function () {
    useRate('155.00');
    fakeSpToday(171);

    $this->artisan('exchange-rate:fetch')->assertSuccessful();
    $this->artisan('exchange-rate:fetch')->assertSuccessful();

    expect(app(ExchangeRateService::class)->rate())->toBe('155.00')
        ->and(AdminNotification::query()->where('type', 'exchange_rate.rejected')->sole()->data)->toEqual(['rate' => '171.00', 'previous_rate' => '155.00', 'reason' => 'jump']);

    ratePanel('staff');
    $this->getJson(route('admin.notifications.index'))->assertOk()->assertJsonPath('meta.unread_count', 0);

    $owner = ratePanel('owner');
    $this->getJson(route('admin.notifications.index'))->assertOk()->assertJsonPath('data.0.type', 'exchange_rate.rejected');
    $this->getJson(route('admin.settings.exchange-rate'))->assertJsonPath('data.rejected.rate', '171.00')->assertJsonPath('data.rejected.reason', 'jump');
    $this->postJson(route('admin.settings.exchange-rate.refresh'))
        ->assertStatus(409)
        ->assertJsonPath('code', 'EXCHANGE_RATE_REJECTED')
        ->assertJsonPath('details', ['rate' => '171.00', 'previous_rate' => '155.00', 'reason' => 'jump', 'can_confirm' => true]);

    $this->postJson(route('admin.settings.exchange-rate.refresh'), ['confirm' => true])
        ->assertOk()
        ->assertJsonPath('data.rate', '171.00')
        ->assertJsonPath('data.source', 'sp_today')
        ->assertJsonPath('data.rejected', null)
        ->assertJsonPath('data.history.0.rate', '171.00')
        ->assertJsonPath('data.history.0.actor.id', $owner->id);

    expect(AuditLog::query()->where('action', 'settings.exchange_rate_refreshed')->sole()->after)->toBe(['rate' => '171.00']);
});

it('never applies a reading outside the bounds, even confirmed', function () {
    useRate('150.00');
    ratePanel('owner');
    $this->putJson(route('admin.settings.exchange-rate.update'), ['mode' => 'auto', 'min_rate' => '140', 'max_rate' => '155'])
        ->assertOk()->assertJsonPath('data.min_rate', '140.00')->assertJsonPath('data.max_rate', '155.00');
    fakeSpToday(156);

    $this->postJson(route('admin.settings.exchange-rate.refresh'), ['confirm' => true])
        ->assertStatus(409)->assertJsonPath('details.reason', 'out_of_bounds')->assertJsonPath('details.can_confirm', false);
    expect(app(ExchangeRateService::class)->rate())->toBe('150.00');

    // Switching the mode keeps the bounds, and one bound is checked against the saved other.
    $this->putJson(route('admin.settings.exchange-rate.update'), ['mode' => 'manual', 'manual_rate' => '152'])->assertOk()->assertJsonPath('data.max_rate', '155.00');
    $this->putJson(route('admin.settings.exchange-rate.update'), ['mode' => 'auto', 'min_rate' => '160'])
        ->assertUnprocessable()->assertJsonValidationErrors('max_rate', 'details');
    $this->putJson(route('admin.settings.exchange-rate.update'), ['mode' => 'auto', 'margin_pct' => '-10', 'min_rate' => null, 'max_rate' => null])
        ->assertOk()->assertJsonPath('data.rate', '135.00')->assertJsonPath('data.max_rate', null);
});

it('tells when the last read failed, until one succeeds', function () {
    $this->travelTo('2026-12-16 10:00:00');
    useRate('155.00');
    $owner = ratePanel('owner');
    config(['smartlife.exchange_rate.key' => null]);
    $this->artisan('exchange-rate:fetch')->assertSuccessful();

    $state = fn () => $this->getJson(route('admin.settings.exchange-rate'))->assertOk()->json('data');
    expect($state()['sp_today'])->toMatchArray(['rate' => '155.00', 'failed_at' => '2026-12-16T10:00:00Z']);

    config(['smartlife.exchange_rate.key' => 'test']);
    fakeSpToday(155);
    $this->artisan('exchange-rate:fetch')->assertSuccessful();
    expect($state()['sp_today']['failed_at'])->toBeNull()->and($state()['history'])->toBe([]);
});

it('keeps the last ten changes of the rate in use, with who made them', function () {
    useRate('150.00');
    $owner = ratePanel('owner');
    foreach (range(1, 11) as $step) {
        $this->putJson(route('admin.settings.exchange-rate.update'), ['mode' => 'manual', 'manual_rate' => (string) (150 + $step)])->assertOk();
    }
    $this->putJson(route('admin.settings.exchange-rate.update'), ['mode' => 'manual', 'manual_rate' => '161'])->assertOk();

    $history = $this->getJson(route('admin.settings.exchange-rate'))->json('data.history');
    expect($history)->toHaveCount(10)
        ->and($history[0])->toMatchArray(['rate' => '161.00', 'source' => 'manual', 'actor' => ['id' => $owner->id, 'name' => $owner->name]])
        ->and($history[9]['rate'])->toBe('152.00');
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

it('requires confirmation of a changed pound total and keeps the confirmed rate', function () {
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

    $payload = [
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
    ];

    useRate('160.00');
    $changed = $this->postJson('/api/v1/orders', $payload)
        ->assertConflict()
        ->assertJsonPath('code', 'PRICE_CHANGED')
        ->assertJsonPath('details.quote.total_syp', '1320');
    expect(Order::count())->toBe(0);

    // A second POST in this test otherwise reuses the controller holding the previous request's rate.
    request()->route()->flushController();
    useRate('159.99');
    $payload['quote_hash'] = $changed->json('details.quote.quote_hash');
    $number = $this->postJson('/api/v1/orders', $payload)
        ->assertCreated()->assertJsonPath('data.total_syp', '1320')->json('data.number');

    useRate('170.00');

    expect(Order::query()->sole()->exchange_rate)->toBe('159.99');
    $this->getJson("/api/v1/orders/{$number}")
        ->assertOk()
        ->assertJsonPath('data.exchange_rate', '159.99')
        ->assertJsonPath('data.items.0.unit_price_syp', '440')
        ->assertJsonPath('data.total_syp', '1320');
    $this->getJson('/api/v1/orders')->assertJsonPath('data.0.total_syp', '1320');
});
