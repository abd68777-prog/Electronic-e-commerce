<?php

use App\Enums\TraderStatus;
use App\Enums\UserType;
use App\Events\TraderStatusChanged;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\TraderProfile;
use App\Models\User;
use App\Models\Variant;
use App\Services\ProductDisplayService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Event;
use Smartlife\Locations\Models\Governorate;

beforeEach(function () {
    $this->withHeader('Accept-Language', '');
});

function tradersPanelAs(string $type): User
{
    app('auth')->forgetGuards();
    $admin = User::query()->where('type', $type)->first()
        ?? User::factory()->{$type}()->create(['name' => $type === 'owner' ? 'المالك' : 'سارة الموظفة']);
    test()->withToken($admin->createToken('admin', ['admin'])->plainTextToken);

    return $admin;
}

function pendingTrader(array $attributes = []): User
{
    // Each applicant gets its own phone: a phone belongs to one account (REQ9).
    $user = User::factory()->customer()->create();
    TraderProfile::factory()->for($user)->create($attributes);

    return $user;
}

/**
 * The price type the user sees on a product with a wholesale price, then back to the panel token.
 */
function priceTypeSeenBy(User $user): string
{
    if (! Product::query()->where('slug', 'wholesale-phone')->exists()) {
        $product = Product::factory()->create(['slug' => 'wholesale-phone', 'is_visible' => true, 'category_id' => Category::factory()->create()->id]);
        ProductImage::factory()->for($product)->create();
        Variant::factory()->for($product)->create(['combination_key' => 'default', 'retail_price' => '900.00', 'wholesale_price' => '777.77']);
        app(ProductDisplayService::class)->recompute($product);
    }

    app('auth')->forgetGuards();

    return test()->withToken($user->createToken('store', ['store'])->plainTextToken)
        ->getJson('/api/v1/products/wholesale-phone')
        ->assertOk()
        ->json('data.variants.0.price_type');
}

describe('list', function () {
    it('lists pending applications oldest first', function () {
        tradersPanelAs('owner');
        $new = pendingTrader(['submitted_at' => now()->subHour()]);
        $old = pendingTrader(['submitted_at' => now()->subDays(2)]);
        User::factory()->trader()->create();

        $this->getJson(route('admin.traders.index', ['status' => 'pending']))
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.id', $old->id)
            ->assertJsonPath('data.1.id', $new->id)
            ->assertJsonPath('data.0.status', 'pending')
            ->assertJsonPath('data.0.phone', $old->phone);
    });

    it('lists other statuses by the latest decision first', function () {
        tradersPanelAs('owner');
        $older = User::factory()->trader()->create();
        $older->traderProfile->update(['decided_at' => now()->subDays(3)]);
        $newer = User::factory()->trader()->create();

        $this->getJson(route('admin.traders.index', ['status' => 'approved']))
            ->assertJsonPath('data.0.id', $newer->id)
            ->assertJsonPath('data.1.id', $older->id);
    });

    it('searches the shop name', function () {
        tradersPanelAs('owner');
        $match = pendingTrader(['shop_name' => 'محل النور']);
        pendingTrader(['shop_name' => 'متجر آخر']);

        $this->getJson(route('admin.traders.index', ['status' => 'pending', 'q' => 'النور']))
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $match->id);
    });

    it('requires the status', function () {
        tradersPanelAs('owner');

        $this->getJson(route('admin.traders.index'))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status'], 'details');
    });

    it('is forbidden to staff', function () {
        tradersPanelAs('staff');

        $this->getJson(route('admin.traders.index', ['status' => 'pending']))
            ->assertForbidden()
            ->assertJsonPath('code', 'FORBIDDEN');
    });
});

describe('detail', function () {
    it('gives the profile, a signed CR image link and the history with its actor', function () {
        $owner = tradersPanelAs('owner');
        $trader = pendingTrader(['cr_image_path' => 'trader-docs/1/cr.jpg']);
        $this->postJson(route('admin.traders.approve', $trader->id))->assertOk();

        $this->getJson(route('admin.traders.show', $trader->id))
            ->assertOk()
            ->assertJsonPath('data.profile.status', 'approved')
            ->assertJsonPath('data.profile.has_cr_image', true)
            ->assertJsonPath('data.user_status', 'active')
            ->assertJsonPath('data.phone_matches_blocked', false)
            ->assertJsonPath('data.history.0.to_status', 'approved')
            ->assertJsonPath('data.history.0.from_status', 'pending')
            ->assertJsonPath('data.history.0.actor', ['id' => $owner->id, 'name' => 'المالك'])
            ->assertJson(fn ($json) => $json->where('data.cr_image_url', fn (string $url) => str_contains($url, 'signature='))->etc());
    });

    it('cannot meet a blocked account with the same phone any more, since a phone has one account', function () {
        tradersPanelAs('owner');
        $trader = pendingTrader();

        // REQ9: users.phone is unique, so phone_matches_blocked of a trader stays false.
        expect(fn () => User::factory()->customer()->blocked()->create(['phone' => $trader->phone]))->toThrow(UniqueConstraintViolationException::class);

        $this->getJson(route('admin.traders.show', $trader->id))
            ->assertJsonPath('data.phone_matches_blocked', false)
            ->assertJsonPath('data.cr_image_url', null);
    });

    it('does not find a user without a trader profile', function () {
        tradersPanelAs('owner');

        $this->getJson(route('admin.traders.show', User::factory()->customer()->create()->id))->assertNotFound();
    });
});

describe('decisions', function () {
    it('approves: the account becomes a trader and sees wholesale prices at once', function () {
        $owner = tradersPanelAs('owner');
        $trader = pendingTrader();
        expect(priceTypeSeenBy($trader))->toBe('retail');

        tradersPanelAs('owner');
        $this->postJson(route('admin.traders.approve', $trader->id))
            ->assertOk()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.profile.decided_at', fn ($at) => $at !== null);

        expect($trader->fresh()->type)->toBe(UserType::Trader)
            ->and(priceTypeSeenBy($trader->fresh()))->toBe('wholesale');
    });

    it('rejects with a reason, and the customer can apply again', function () {
        tradersPanelAs('owner');
        $trader = pendingTrader();

        $this->postJson(route('admin.traders.reject', $trader->id), ['reason' => 'السجل غير واضح'])
            ->assertOk()
            ->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.profile.last_reason', 'السجل غير واضح');

        app('auth')->forgetGuards();
        $this->withToken($trader->createToken('store', ['store'])->plainTextToken)
            ->postJson(route('store.me.trader-application'), ['shop_name' => 'محل جديد', 'governorate_id' => Governorate::factory()->create()->id, 'district_other' => 'المزة', 'address' => 'شارع'])
            ->assertOk()
            ->assertJsonPath('data.status', 'pending');
    });

    it('refuses a new application from an approved trader', function () {
        $trader = User::factory()->trader()->create();
        app('auth')->forgetGuards();

        $this->withToken($trader->createToken('store', ['store'])->plainTextToken)
            ->postJson(route('store.me.trader-application'), ['shop_name' => 'محل', 'governorate_id' => Governorate::factory()->create()->id, 'district_other' => 'المزة', 'address' => 'شارع'])
            ->assertConflict()
            ->assertJsonPath('details.status', 'approved');
    });

    it('suspends without signing out, prices at retail, and reactivates', function () {
        tradersPanelAs('owner');
        $trader = User::factory()->trader()->create();
        $trader->createToken('store', ['store']);

        $this->postJson(route('admin.traders.suspend', $trader->id), ['reason' => 'تأخر بالدفع'])
            ->assertOk()
            ->assertJsonPath('data.status', 'suspended')
            ->assertJsonPath('data.profile.last_reason', 'تأخر بالدفع');

        expect($trader->tokens()->count())->toBe(1)
            ->and(priceTypeSeenBy($trader))->toBe('retail');

        tradersPanelAs('owner');
        $this->postJson(route('admin.traders.reactivate', $trader->id))
            ->assertOk()
            ->assertJsonPath('data.status', 'approved');

        expect(priceTypeSeenBy($trader))->toBe('wholesale');
    });

    it('requires a reason to reject or suspend', function (string $route) {
        tradersPanelAs('owner');

        $this->postJson(route($route, User::factory()->trader()->create()->id), [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['reason'], 'details');
    })->with(['admin.traders.reject', 'admin.traders.suspend']);

    it('refuses a transition from the wrong status', function (TraderStatus $status, string $route) {
        tradersPanelAs('owner');
        $trader = User::factory()->trader($status)->create();

        $this->postJson(route($route, $trader->id), ['reason' => 'x'])
            ->assertConflict()
            ->assertJsonPath('code', 'STATE_CONFLICT')
            ->assertJsonPath('details.status', $status->value);

        expect($trader->traderProfile->fresh()->status)->toBe($status);
    })->with([
        'approve an approved trader' => [TraderStatus::Approved, 'admin.traders.approve'],
        'approve a suspended trader' => [TraderStatus::Suspended, 'admin.traders.approve'],
        'reject an approved trader' => [TraderStatus::Approved, 'admin.traders.reject'],
        'suspend a pending trader' => [TraderStatus::Pending, 'admin.traders.suspend'],
        'suspend a rejected trader' => [TraderStatus::Rejected, 'admin.traders.suspend'],
        'reactivate an approved trader' => [TraderStatus::Approved, 'admin.traders.reactivate'],
    ]);

    it('dispatches one event per decision and none on a conflict', function () {
        Event::fake([TraderStatusChanged::class]);
        tradersPanelAs('owner');
        $trader = pendingTrader();

        $this->postJson(route('admin.traders.reject', $trader->id), ['reason' => 'ناقص'])->assertOk();
        $this->postJson(route('admin.traders.reject', $trader->id), ['reason' => 'ناقص'])->assertConflict();

        Event::assertDispatchedTimes(TraderStatusChanged::class, 1);
        Event::assertDispatched(TraderStatusChanged::class, fn ($event) => $event->from === TraderStatus::Pending
            && $event->to === TraderStatus::Rejected
            && $event->reason === 'ناقص');
    });
});
