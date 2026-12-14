<?php

use App\Enums\OrderStatus;
use App\Enums\TraderSource;
use App\Enums\TraderStatus;
use App\Enums\UserStatus;
use App\Enums\UserType;
use App\Models\Address;
use App\Models\Order;
use App\Models\User;
use App\Services\PricingService;
use Smartlife\Locations\Models\Governorate;

beforeEach(function () {
    $this->withHeader('Accept-Language', '');
});

function customersPanelAs(string $type): User
{
    app('auth')->forgetGuards();
    $admin = User::factory()->{$type}()->create(['name' => $type === 'owner' ? 'المالك' : 'سارة الموظفة']);
    test()->withToken($admin->createToken('admin', ['admin'])->plainTextToken);

    return $admin;
}

describe('list', function () {
    it('lists store accounts only, newest first, with order counts and the confirmed total', function () {
        customersPanelAs('owner');
        $old = User::factory()->customer()->create(['created_at' => now()->subDay()]);
        $new = User::factory()->customer()->create();
        Order::factory()->for($new)->create(['status' => OrderStatus::Delivered, 'total' => '1000.00']);
        Order::factory()->for($new)->create(['status' => OrderStatus::Confirmed, 'total' => '250.50']);
        Order::factory()->for($new)->create(['status' => OrderStatus::Cancelled, 'total' => '5000.00']);
        Order::factory()->for($new)->create(['status' => OrderStatus::PendingConfirmation, 'total' => '700.00']);

        $this->getJson(route('admin.customers.index'))
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.id', $new->id)
            ->assertJsonPath('data.0.orders_count', 4)
            ->assertJsonPath('data.0.confirmed_total', '1250.50')
            ->assertJsonPath('data.1.id', $old->id)
            ->assertJsonPath('data.1.confirmed_total', '0.00');
    });

    it('filters by each field', function (User $match, array $query) {
        customersPanelAs('staff');
        User::factory()->customer()->create(['name' => 'غيره', 'phone' => '+963933000000']);

        $this->getJson(route('admin.customers.index', $query))
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $match->id);
    })->with([
        'type' => [fn () => User::factory()->trader()->create(), fn () => ['type' => 'trader']],
        'status' => [fn () => User::factory()->customer()->blocked()->create(), fn () => ['status' => 'blocked']],
        'name' => [fn () => User::factory()->customer()->create(['name' => 'سامر الخطيب']), fn () => ['q' => 'الخطيب']],
        'email' => [fn () => User::factory()->customer()->create(['email' => 'samer@example.com']), fn () => ['q' => 'SAMER@']],
        'local phone' => [fn () => User::factory()->customer()->create(['phone' => '+963944123456']), fn () => ['q' => '0944 123 456']],
    ]);

    it('sorts by orders, confirmed purchases and sign-up date, newest first on equal values', function (string $sort, array $order) {
        customersPanelAs('staff');
        $users = [
            'a' => User::factory()->customer()->create(['created_at' => '2026-03-01 10:00:00']),
            'b' => User::factory()->customer()->create(['created_at' => '2026-03-03 10:00:00']),
            'c' => User::factory()->customer()->create(['created_at' => '2026-03-02 10:00:00']),
            'd' => User::factory()->customer()->create(['created_at' => '2026-03-04 10:00:00']),
        ];
        // a: 3 orders, 30.00 confirmed. c: 2 orders, 50.00 confirmed. b and d: none (a tie, d is newer).
        Order::factory()->count(3)->for($users['a'])->create(['status' => OrderStatus::Delivered, 'total' => '10.00']);
        Order::factory()->for($users['c'])->create(['status' => OrderStatus::Delivered, 'total' => '50.00']);
        Order::factory()->for($users['c'])->create(['status' => OrderStatus::Cancelled, 'total' => '999.00']);

        $ids = collect($this->getJson(route('admin.customers.index', ['sort' => $sort]))->assertOk()->json('data'))->pluck('id')->all();

        expect($ids)->toBe(array_map(fn (string $key) => $users[$key]->id, $order));
    })->with([
        'most orders' => ['-orders', ['a', 'c', 'd', 'b']],
        'fewest orders' => ['orders', ['d', 'b', 'c', 'a']],
        'most purchases' => ['-total', ['c', 'a', 'd', 'b']],
        'fewest purchases, none first' => ['total', ['d', 'b', 'a', 'c']],
        'newest sign-up' => ['-created', ['d', 'b', 'c', 'a']],
        'oldest sign-up' => ['created', ['a', 'c', 'b', 'd']],
    ]);

    it('filters by sign-up date in Damascus days', function () {
        customersPanelAs('staff');
        $late = User::factory()->customer()->create(['created_at' => '2026-03-01 22:30:00']);
        User::factory()->customer()->create(['created_at' => '2026-03-01 20:00:00']);

        $this->getJson(route('admin.customers.index', ['from' => '2026-03-02', 'to' => '2026-03-02']))
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $late->id);
    });

    it('validates the sort and the dates', function (array $query, string $field) {
        customersPanelAs('staff');

        $this->getJson(route('admin.customers.index', $query))
            ->assertUnprocessable()
            ->assertJsonValidationErrors([$field], 'details');
    })->with([
        'unknown sort' => [['sort' => 'name'], 'sort'],
        'to before from' => [['from' => '2026-03-05', 'to' => '2026-03-01'], 'to'],
        'not a date' => [['from' => '05/03/2026'], 'from'],
    ]);

    it('gives the trader status of traders', function () {
        customersPanelAs('staff');
        User::factory()->trader(TraderStatus::Suspended)->create();

        $this->getJson(route('admin.customers.index'))
            ->assertJsonPath('data.0.type', 'trader')
            ->assertJsonPath('data.0.trader_status', 'suspended');
    });
});

describe('detail', function () {
    it('shows the addresses and the trader profile', function () {
        customersPanelAs('staff');
        $trader = User::factory()->trader()->create();
        Address::factory()->for($trader)->create();

        $this->getJson(route('admin.customers.show', $trader->id))
            ->assertOk()
            ->assertJsonCount(1, 'data.addresses')
            ->assertJsonPath('data.trader.status', 'approved')
            ->assertJsonPath('data.blocked_by', null);
    });

    it('shows the block reason to the owner only', function () {
        $owner = customersPanelAs('owner');
        $customer = User::factory()->customer()->blocked('احتيال')->create(['blocked_by' => $owner->id]);

        $this->getJson(route('admin.customers.show', $customer->id))
            ->assertJsonPath('data.blocked_reason', 'احتيال')
            ->assertJsonPath('data.blocked_by', ['id' => $owner->id, 'name' => 'المالك']);

        customersPanelAs('staff');
        $this->getJson(route('admin.customers.show', $customer->id))
            ->assertOk()
            ->assertJsonPath('data.blocked_reason', null)
            ->assertJsonPath('data.status', 'blocked');
    });

    it('does not find panel accounts', function () {
        customersPanelAs('owner');

        $this->getJson(route('admin.customers.show', User::factory()->staff()->create()->id))
            ->assertNotFound()
            ->assertJsonPath('code', 'NOT_FOUND');
    });
});

describe('block', function () {
    it('blocks with a reason and revokes every token', function () {
        $owner = customersPanelAs('owner');
        $customer = User::factory()->customer()->create(['password' => 'secret-pass']);
        $token = $customer->createToken('store', ['store'])->plainTextToken;
        $customer->createToken('store', ['store']);

        $this->postJson(route('admin.customers.block', $customer->id), ['reason' => 'احتيال'])
            ->assertOk()
            ->assertJsonPath('data.status', 'blocked')
            ->assertJsonPath('data.blocked_reason', 'احتيال')
            ->assertJsonPath('data.blocked_by.id', $owner->id);

        expect($customer->tokens()->count())->toBe(0);

        app('auth')->forgetGuards();
        $this->withToken($token)->getJson(route('store.me.show'))->assertUnauthorized();

        $this->withToken('')->postJson(route('store.auth.login'), ['email' => $customer->email, 'password' => 'secret-pass'])
            ->assertForbidden()
            ->assertJsonPath('code', 'ACCOUNT_BLOCKED');
    });

    it('requires a reason', function () {
        customersPanelAs('owner');

        $this->postJson(route('admin.customers.block', User::factory()->customer()->create()->id), ['reason' => ''])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['reason'], 'details');
    });

    it('refuses an account that is already blocked', function () {
        customersPanelAs('owner');
        $customer = User::factory()->customer()->blocked()->create();

        $this->postJson(route('admin.customers.block', $customer->id), ['reason' => 'مرة ثانية'])
            ->assertConflict()
            ->assertJsonPath('code', 'STATE_CONFLICT');
    });

    it('does not find panel accounts', function () {
        customersPanelAs('owner');
        $staff = User::factory()->staff()->create();

        $this->postJson(route('admin.customers.block', $staff->id), ['reason' => 'x'])->assertNotFound();
        expect($staff->fresh()->status)->toBe(UserStatus::Active);
    });

    it('is forbidden to staff', function (string $route) {
        customersPanelAs('staff');

        $this->postJson(route($route, User::factory()->customer()->create()->id), ['reason' => 'x'])
            ->assertForbidden()
            ->assertJsonPath('code', 'FORBIDDEN');
    })->with(['admin.customers.block', 'admin.customers.unblock']);
});

describe('unblock', function () {
    it('makes the account active and leaves the trader profile approved', function () {
        customersPanelAs('owner');
        $trader = User::factory()->trader()->blocked()->create();

        $this->postJson(route('admin.customers.unblock', $trader->id))
            ->assertOk()
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.blocked_at', null)
            ->assertJsonPath('data.blocked_reason', null)
            ->assertJsonPath('data.trader.status', 'approved');

        expect(app(PricingService::class)->isApprovedTrader($trader->fresh()))->toBeTrue();
    });

    it('refuses an account that is not blocked', function () {
        customersPanelAs('owner');

        $this->postJson(route('admin.customers.unblock', User::factory()->customer()->create()->id))
            ->assertConflict()
            ->assertJsonPath('code', 'STATE_CONFLICT')
            ->assertJsonPath('details.status', 'active');
    });
});

describe('convert to trader', function () {
    function panelShopInput(): array
    {
        return ['shop_name' => 'محل النور', 'governorate_id' => Governorate::factory()->create()->id, 'district_other' => 'الميدان', 'address' => 'شارع الثورة'];
    }

    it('makes a customer an approved trader by hand', function () {
        $owner = customersPanelAs('owner');
        $customer = User::factory()->customer()->create();

        $this->postJson(route('admin.customers.convert-to-trader', $customer->id), panelShopInput())
            ->assertOk()
            ->assertJsonPath('data.id', $customer->id)
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.source', 'manual')
            ->assertJsonPath('data.shop_name', 'محل النور')
            ->assertJsonPath('data.history.0.from_status', null)
            ->assertJsonPath('data.history.0.to_status', 'approved')
            ->assertJsonPath('data.history.0.actor.id', $owner->id);

        expect($customer->fresh()->type)->toBe(UserType::Trader)
            ->and($customer->traderProfile->source)->toBe(TraderSource::Manual);
    });

    it('replaces a rejected application', function () {
        customersPanelAs('owner');
        $user = User::factory()->trader(TraderStatus::Rejected)->create(['type' => UserType::Customer]);

        $this->postJson(route('admin.customers.convert-to-trader', $user->id), panelShopInput())
            ->assertOk()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.history.0.from_status', 'rejected');
    });

    it('refuses a trader', function () {
        customersPanelAs('owner');
        $trader = User::factory()->trader()->create();

        $this->postJson(route('admin.customers.convert-to-trader', $trader->id), panelShopInput())
            ->assertConflict()
            ->assertJsonPath('code', 'STATE_CONFLICT')
            ->assertJsonPath('details.status', 'approved');
    });

    it('validates the shop', function () {
        customersPanelAs('owner');

        $this->postJson(route('admin.customers.convert-to-trader', User::factory()->customer()->create()->id), ['shop_name' => ''])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['shop_name', 'governorate_id', 'address', 'district_id'], 'details');
    });

    it('is forbidden to staff', function () {
        customersPanelAs('staff');

        $this->postJson(route('admin.customers.convert-to-trader', User::factory()->customer()->create()->id), panelShopInput())->assertForbidden();
    });
});
