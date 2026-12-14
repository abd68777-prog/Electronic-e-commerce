<?php

use App\Enums\TraderSource;
use App\Enums\TraderStatus;
use App\Enums\UserType;
use App\Events\TraderApplied;
use App\Models\Address;
use App\Models\TraderProfile;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Smartlife\Locations\Models\District;
use Smartlife\Locations\Models\Governorate;

beforeEach(function () {
    $this->withHeader('Accept-Language', '');
});

function storeUserToken(User $user): string
{
    return $user->createToken('store', ['store'])->plainTextToken;
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function addressInput(array $overrides = []): array
{
    $district = District::factory()->create();

    return [
        'label' => 'المنزل',
        'governorate_id' => $district->governorate_id,
        'district_id' => $district->id,
        'address_line' => 'شارع بغداد، بناء 3',
        'lat' => 33.5138,
        'lng' => 36.2765,
        ...$overrides,
    ];
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function shopInput(array $overrides = []): array
{
    $governorate = Governorate::factory()->create();

    return [
        'shop_name' => 'محل الحياة',
        'governorate_id' => $governorate->id,
        'district_other' => 'حي الورود',
        'address' => 'شارع الثورة',
        ...$overrides,
    ];
}

describe('/me', function () {
    it('returns the current store user', function () {
        $user = User::factory()->create();

        $this->withToken(storeUserToken($user))->getJson(route('store.me.show'))
            ->assertOk()
            ->assertJsonPath('data.id', $user->id)
            ->assertJsonPath('data.can_checkout', true);
    });

    it('updates the name, phone and locale but never the email', function () {
        $user = User::factory()->create(['email' => 'a@example.com']);

        $this->withToken(storeUserToken($user))->patchJson(route('store.me.update'), [
            'name' => 'اسم جديد', 'phone' => '0944123456', 'locale' => 'en', 'email' => 'b@example.com',
        ])
            ->assertOk()
            ->assertJsonPath('data.name', 'اسم جديد')
            ->assertJsonPath('data.phone', '+963944123456')
            ->assertJsonPath('data.locale', 'en')
            ->assertJsonPath('data.email', 'a@example.com');
    });

    it('keeps one account per phone when the phone changes', function () {
        $user = User::factory()->create(['phone' => '+963944123456']);
        User::factory()->create(['phone' => '+963933000111']);
        $token = storeUserToken($user);

        $this->withToken($token)->patchJson(route('store.me.update'), ['phone' => '0944 123 456'])->assertOk();
        $this->withToken($token)->patchJson(route('store.me.update'), ['phone' => '0933000111'])
            ->assertUnprocessable()
            ->assertJsonPath('details.phone.0', 'رقم الهاتف مستخدم بحساب آخر.');
    });

    it('does not let a trader clear their phone', function () {
        $trader = User::factory()->trader()->create(['phone' => '+963944123456']);

        $this->withToken(storeUserToken($trader))->patchJson(route('store.me.update'), ['phone' => null])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['phone'], 'details');
    });
});

describe('PUT /me/password', function () {
    it('changes the password, revokes the other tokens and keeps the current one', function () {
        $user = User::factory()->create();
        $current = storeUserToken($user);
        storeUserToken($user);

        $this->withToken($current)->putJson(route('store.me.password'), [
            'current_password' => 'password', 'password' => 'new-password',
        ])->assertNoContent();

        expect($user->tokens()->count())->toBe(1)
            ->and($user->tokens()->sole()->getKey())->toBe((int) explode('|', $current)[0]);

        $this->withToken($current)->getJson(route('store.me.show'))->assertOk();
    });

    it('rejects a wrong current password', function () {
        $user = User::factory()->create();

        $this->withToken(storeUserToken($user))->putJson(route('store.me.password'), [
            'current_password' => 'wrong', 'password' => 'new-password',
        ])->assertUnprocessable()->assertJsonValidationErrors(['current_password'], 'details');
    });
});

describe('/me/addresses', function () {
    it('makes the first address the default automatically', function () {
        $user = User::factory()->create();

        $this->withToken(storeUserToken($user))->postJson(route('store.me.addresses.store'), addressInput())
            ->assertCreated()
            ->assertJsonPath('data.is_default', true)
            ->assertJsonPath('data.lat', 33.5138)
            ->assertJsonStructure(['data' => ['governorate' => ['id', 'name'], 'district' => ['id', 'name']]]);
    });

    it('keeps a single default address when two defaults are added in a row', function () {
        $user = User::factory()->create();
        $token = storeUserToken($user);

        $first = $this->withToken($token)->postJson(route('store.me.addresses.store'), addressInput(['is_default' => true]))->json('data.id');
        $second = $this->withToken($token)->postJson(route('store.me.addresses.store'), addressInput(['is_default' => true]))->json('data.id');

        expect($user->addresses()->where('is_default', true)->pluck('id')->all())->toBe([$second]);

        $this->withToken($token)->getJson(route('store.me.addresses.index'))
            ->assertOk()
            ->assertJsonPath('data.0.id', $second)
            ->assertJsonPath('data.1.id', $first);
    });

    it('makes an address the default with is_default alone', function () {
        $user = User::factory()->create();
        Address::factory()->for($user)->create(['is_default' => true]);
        $other = Address::factory()->for($user)->create();

        $this->withToken(storeUserToken($user))
            ->patchJson(route('store.me.addresses.update', $other), ['is_default' => true])
            ->assertOk()
            ->assertJsonPath('data.is_default', true);

        expect($user->addresses()->where('is_default', true)->sole()->id)->toBe($other->id);
    });

    it('makes the newest remaining address the default when the default is deleted', function () {
        $user = User::factory()->create();
        $default = Address::factory()->for($user)->create(['is_default' => true]);
        Address::factory()->for($user)->create();
        $newest = Address::factory()->for($user)->create();

        $this->withToken(storeUserToken($user))
            ->deleteJson(route('store.me.addresses.destroy', $default))
            ->assertNoContent();

        expect($newest->fresh()->is_default)->toBeTrue()
            ->and($user->addresses()->where('is_default', true)->count())->toBe(1);
    });

    it('hides the addresses of another user', function (string $method, string $route) {
        $address = Address::factory()->create();

        $this->withToken(storeUserToken(User::factory()->create()))
            ->json($method, route($route, $address), addressInput())
            ->assertNotFound()
            ->assertJsonPath('code', 'NOT_FOUND');

        expect($address->fresh())->not->toBeNull();
    })->with([
        'show' => ['GET', 'store.me.addresses.show'],
        'update' => ['PATCH', 'store.me.addresses.update'],
        'delete' => ['DELETE', 'store.me.addresses.destroy'],
    ]);

    it('requires a district that belongs to the governorate', function (Closure $overrides) {
        $this->withToken(storeUserToken(User::factory()->create()))
            ->postJson(route('store.me.addresses.store'), addressInput($overrides()))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['district_id'], 'details');
    })->with([
        'no district' => fn () => ['district_id' => null],
        'another governorate' => fn () => ['district_id' => District::factory()->create()->id],
    ]);
});

describe('trader application', function () {
    it('returns null trader data for a customer who never applied', function () {
        $this->withToken(storeUserToken(User::factory()->create()))
            ->getJson(route('store.me.trader'))
            ->assertOk()
            ->assertExactJson(['data' => null]);
    });

    it('creates a pending upgrade profile and the user stays a customer who can check out', function () {
        Event::fake([TraderApplied::class]);
        Storage::fake('local');
        $user = User::factory()->create(['phone' => null]);
        $token = storeUserToken($user);

        $this->withToken($token)->post(route('store.me.trader-application'), shopInput([
            'phone' => '0944123456', 'cr_image' => UploadedFile::fake()->image('cr.png'),
        ]), ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.source', 'upgrade')
            ->assertJsonPath('data.has_cr_image', true)
            ->assertJsonMissingPath('data.cr_image_path');

        $user->refresh();
        expect($user->type)->toBe(UserType::Customer)
            ->and($user->phone)->toBe('+963944123456')
            ->and($user->traderProfile->statusHistory()->sole()->to_status)->toBe(TraderStatus::Pending);

        Storage::disk('local')->assertExists($user->traderProfile->cr_image_path);
        Event::assertDispatched(TraderApplied::class, fn (TraderApplied $event) => ! $event->reapply);

        $this->withToken($token)->getJson(route('store.me.show'))
            ->assertJsonPath('data.type', 'customer')
            ->assertJsonPath('data.trader_status', 'pending')
            ->assertJsonPath('data.pricing_tier', 'retail')
            ->assertJsonPath('data.can_checkout', true);
    });

    it('refuses an application with a phone used by another account', function () {
        User::factory()->create(['phone' => '+963933000111']);

        $this->withToken(storeUserToken(User::factory()->create(['phone' => null])))
            ->postJson(route('store.me.trader-application'), shopInput(['phone' => '0933000111']))
            ->assertUnprocessable()
            ->assertJsonPath('details.phone.0', 'رقم الهاتف مستخدم بحساب آخر.');
    });

    it('requires a phone when the account has none', function () {
        $this->withToken(storeUserToken(User::factory()->create(['phone' => null])))
            ->postJson(route('store.me.trader-application'), shopInput())
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['phone'], 'details');
    });

    it('resubmits a rejected application and keeps the reason visible before that', function () {
        Event::fake([TraderApplied::class]);
        $profile = TraderProfile::factory()->status(TraderStatus::Rejected)->create(['last_reason' => 'السجل غير واضح']);
        $token = storeUserToken($profile->user);

        $this->withToken($token)->getJson(route('store.me.trader'))
            ->assertOk()
            ->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.last_reason', 'السجل غير واضح');

        $this->withToken($token)->postJson(route('store.me.trader-application'), shopInput(['shop_name' => 'المحل الجديد']))
            ->assertOk()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.shop_name', 'المحل الجديد')
            ->assertJsonPath('data.source', TraderSource::Signup->value);

        expect($profile->statusHistory()->sole()->only(['from_status', 'to_status']))
            ->toBe(['from_status' => TraderStatus::Rejected, 'to_status' => TraderStatus::Pending]);
        Event::assertDispatched(TraderApplied::class, fn (TraderApplied $event) => $event->reapply);
    });

    it('returns STATE_CONFLICT from any other state', function (TraderStatus $status) {
        $profile = TraderProfile::factory()->status($status)->create();

        $this->withToken(storeUserToken($profile->user))
            ->postJson(route('store.me.trader-application'), shopInput())
            ->assertConflict()
            ->assertJsonPath('code', 'STATE_CONFLICT');

        expect($profile->fresh()->status)->toBe($status);
    })->with([TraderStatus::Pending, TraderStatus::Approved, TraderStatus::Suspended]);
});

it('forbids an admin token on account routes', function () {
    $this->withToken(User::factory()->owner()->create()->createToken('admin', ['admin'])->plainTextToken)
        ->getJson(route('store.me.show'))
        ->assertForbidden()
        ->assertJsonPath('code', 'FORBIDDEN');
});

it('returns UNAUTHENTICATED without a token', function () {
    $this->getJson(route('store.me.addresses.index'))->assertUnauthorized();
});
