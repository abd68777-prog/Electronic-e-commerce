<?php

use App\Enums\EmailEvent;
use App\Enums\TraderSource;
use App\Enums\TraderStatus;
use App\Enums\UserType;
use App\Events\TraderApplied;
use App\Mail\TransactionalEmail;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Smartlife\Locations\Models\District;
use Smartlife\Locations\Models\Governorate;

beforeEach(function () {
    // The Symfony test client sends "Accept-Language: en-us" by default; clear it (Arabic).
    $this->withHeader('Accept-Language', '');
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function traderRegistration(array $overrides = []): array
{
    $district = District::factory()->create();

    return [
        'type' => 'trader',
        'name' => 'تاجر',
        'email' => 'shop@example.com',
        'password' => 'secret-pass',
        'phone' => '+963944123456',
        'shop_name' => 'محل الحياة',
        'governorate_id' => $district->governorate_id,
        'district_id' => $district->id,
        'address' => 'شارع بغداد',
        ...$overrides,
    ];
}

function loginAs(User $user, string $password = 'password'): TestResponse
{
    return test()->postJson(route('store.auth.login'), ['email' => $user->email, 'password' => $password]);
}

describe('POST /auth/register', function () {
    it('registers a customer with the required fields only', function () {
        $response = $this->postJson(route('store.auth.register'), [
            'type' => 'customer',
            'name' => 'أحمد',
            'email' => 'Ahmad@Example.com',
            'password' => 'secret-pass',
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.user.email', 'ahmad@example.com')
            ->assertJsonPath('data.user.type', 'customer')
            ->assertJsonPath('data.user.locale', 'ar')
            ->assertJsonPath('data.user.trader_status', null)
            ->assertJsonPath('data.user.pricing_tier', 'retail')
            ->assertJsonPath('data.user.can_checkout', true);

        $this->withToken($response->json('data.token'))->postJson(route('store.auth.logout'))->assertNoContent();
    });

    it('registers a trader as a pending signup application', function () {
        Event::fake([TraderApplied::class]);
        Storage::fake('local');

        $response = $this->post(route('store.auth.register'), traderRegistration([
            'cr_image' => UploadedFile::fake()->image('cr.jpg'),
        ]), ['Accept' => 'application/json']);

        $response->assertCreated()
            ->assertJsonPath('data.user.type', 'trader')
            ->assertJsonPath('data.user.trader_status', 'pending')
            ->assertJsonPath('data.user.pricing_tier', 'retail')
            ->assertJsonPath('data.user.can_checkout', false);

        $profile = User::firstWhere('email', 'shop@example.com')->traderProfile;

        expect($profile->status)->toBe(TraderStatus::Pending)
            ->and($profile->source)->toBe(TraderSource::Signup)
            ->and($profile->submitted_at)->not->toBeNull()
            ->and($profile->statusHistory()->sole()->only(['from_status', 'to_status']))->toBe(['from_status' => null, 'to_status' => TraderStatus::Pending])
            ->and($profile->cr_image_path)->toStartWith("trader-docs/{$profile->user_id}/");

        Storage::disk('local')->assertExists($profile->cr_image_path);
        Event::assertDispatched(TraderApplied::class, fn (TraderApplied $event) => $event->profile->is($profile) && ! $event->reapply);
    });

    it('rejects a trader without a required field', function (string $field) {
        $this->postJson(route('store.auth.register'), traderRegistration([$field => null]))
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrors([$field], 'details');
    })->with(['shop_name', 'phone', 'governorate_id', 'address']);

    it('rejects a trader without a district or with a district of another governorate', function (Closure $district) {
        $this->postJson(route('store.auth.register'), traderRegistration($district()))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['district_id'], 'details');
    })->with([
        'no district' => fn () => ['district_id' => null, 'district_other' => null],
        'another governorate' => fn () => ['district_id' => District::factory()->create()->id],
    ]);

    it('accepts a free-text district instead of a district id', function () {
        $governorate = Governorate::factory()->create();

        $this->postJson(route('store.auth.register'), traderRegistration([
            'governorate_id' => $governorate->id, 'district_id' => null, 'district_other' => 'حي الورود',
        ]))->assertCreated();

        expect(User::firstWhere('email', 'shop@example.com')->traderProfile->district_other)->toBe('حي الورود');
    });

    it('rejects an email already registered in another letter case', function () {
        User::factory()->create(['email' => 'test@x.com']);

        $this->postJson(route('store.auth.register'), [
            'type' => 'customer', 'name' => 'أحمد', 'email' => 'Test@X.com', 'password' => 'secret-pass',
        ])
            ->assertUnprocessable()
            ->assertJsonPath('details.email.0', 'هذا البريد مسجّل، سجّل دخولك أو استعد كلمة المرور');
    });

    it('stores a local phone number in international form', function () {
        $this->postJson(route('store.auth.register'), [
            'type' => 'customer', 'name' => 'أحمد', 'email' => 'a@example.com', 'password' => 'secret-pass', 'phone' => '0944 123 456',
        ])->assertCreated()->assertJsonPath('data.user.phone', '+963944123456');
    });

    it('rejects a phone already used by another account, written in any form', function (Closure $owner) {
        $owner();

        $this->postJson(route('store.auth.register'), [
            'type' => 'customer', 'name' => 'أحمد', 'email' => 'a@example.com', 'password' => 'secret-pass', 'phone' => '0944 123 456',
        ])
            ->assertUnprocessable()
            ->assertJsonPath('details.phone.0', 'رقم الهاتف مستخدم بحساب آخر.');
    })->with([
        'an active account' => [fn () => User::factory()->customer()->create(['phone' => '+963944123456'])],
        'a blocked account' => [fn () => User::factory()->customer()->blocked()->create(['phone' => '+963944123456'])],
    ]);

    it('lets several accounts sign up without a phone', function () {
        User::factory()->customer()->create(['phone' => null]);

        $this->postJson(route('store.auth.register'), [
            'type' => 'customer', 'name' => 'أحمد', 'email' => 'a@example.com', 'password' => 'secret-pass',
        ])->assertCreated()->assertJsonPath('data.user.phone', null);
    });
});

describe('POST /auth/login', function () {
    it('returns a store token and records the login time', function () {
        $user = User::factory()->trader(TraderStatus::Approved)->create();

        loginAs($user)->assertOk()
            ->assertJsonPath('data.user.id', $user->id)
            ->assertJsonPath('data.user.pricing_tier', 'wholesale');

        expect($user->fresh()->last_login_at)->not->toBeNull()
            ->and($user->tokens()->sole()->abilities)->toBe(['store']);
    });

    it('rejects a wrong password with a validation error on email', function () {
        loginAs(User::factory()->create(), 'wrong-password')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email'], 'details');
    });

    it('locks the email for 15 minutes after 5 failed attempts, even for the right password', function () {
        $user = User::factory()->create();

        foreach (range(1, 5) as $attempt) {
            loginAs($user, 'wrong-password')->assertUnprocessable();
        }

        loginAs($user)
            ->assertTooManyRequests()
            ->assertJsonPath('code', 'LOGIN_THROTTLED')
            ->assertHeader('Retry-After')
            ->assertJson(fn ($json) => $json->where('details.retry_after', fn (int $seconds) => $seconds > 0 && $seconds <= 900)->etc());
    });

    it('rejects a blocked user with ACCOUNT_BLOCKED', function () {
        loginAs(User::factory()->blocked()->create())
            ->assertForbidden()
            ->assertExactJson(['code' => 'ACCOUNT_BLOCKED', 'message' => 'تم إيقاف حسابك، تواصل مع المتجر', 'details' => []]);
    });

    it('rejects admin accounts as wrong credentials', function (UserType $type) {
        loginAs(User::factory()->create(['type' => $type]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email'], 'details');
    })->with([UserType::Owner, UserType::Staff]);
});

describe('store.auth middleware', function () {
    it('revokes every token of a blocked user and returns ACCOUNT_BLOCKED', function () {
        $user = User::factory()->create();
        $token = $user->createToken('store', ['store'])->plainTextToken;
        $user->createToken('store', ['store']);
        $user->update(['status' => 'blocked']);

        $this->withToken($token)->postJson(route('store.auth.logout'))
            ->assertForbidden()
            ->assertJsonPath('code', 'ACCOUNT_BLOCKED');

        expect($user->tokens()->count())->toBe(0);
    });

    it('forbids an admin token on a store route', function () {
        $token = User::factory()->staff()->create()->createToken('admin', ['admin'])->plainTextToken;

        $this->withToken($token)->postJson(route('store.auth.logout'))
            ->assertForbidden()
            ->assertJsonPath('code', 'FORBIDDEN');
    });

    it('returns UNAUTHENTICATED without a token', function () {
        $this->postJson(route('store.auth.logout'))
            ->assertUnauthorized()
            ->assertJsonPath('code', 'UNAUTHENTICATED');
    });
});

describe('store.optional middleware', function () {
    beforeEach(function () {
        Route::middleware(['api', 'store.optional'])->get('api/v1/__whoami', fn () => ['id' => auth()->id()]);
    });

    it('identifies a customer or trader with a valid store token', function () {
        $user = User::factory()->create();

        $this->withToken($user->createToken('store', ['store'])->plainTextToken)
            ->getJson('api/v1/__whoami')
            ->assertExactJson(['id' => $user->id]);
    });

    it('continues as a guest for an invalid, admin or blocked token', function (Closure $token) {
        $this->withToken($token())->getJson('api/v1/__whoami')->assertOk()->assertExactJson(['id' => null]);
    })->with([
        'invalid' => fn () => 'not-a-token',
        'admin' => fn () => User::factory()->staff()->create()->createToken('admin', ['admin'])->plainTextToken,
        'blocked' => fn () => User::factory()->blocked()->create()->createToken('store', ['store'])->plainTextToken,
    ]);
});

describe('password reset', function () {
    it('answers forgot-password the same way whether or not the email exists', function () {
        Mail::fake();
        $user = User::factory()->create(['locale' => 'en']);

        $existing = $this->postJson(route('store.auth.forgot-password'), ['email' => $user->email]);
        $missing = $this->postJson(route('store.auth.forgot-password'), ['email' => 'nobody@example.com']);

        $existing->assertStatus(202);
        expect($missing->status())->toBe(202)
            ->and($missing->json())->toBe($existing->json());

        Mail::assertQueued(TransactionalEmail::class, fn (TransactionalEmail $mail) => $mail->event === EmailEvent::PasswordReset
            && $mail->hasTo($user->email)
            && $mail->emailLocale === 'en'
            && str_starts_with($mail->data['links']['reset'], config('smartlife.store_url').'/en/auth/reset?token='));
        Mail::assertQueuedCount(1);
    });

    it('does not send a store reset link to an admin account', function () {
        Mail::fake();

        $this->postJson(route('store.auth.forgot-password'), ['email' => User::factory()->owner()->create()->email])->assertStatus(202);

        Mail::assertNothingQueued();
    });

    it('sets the new password and revokes every token', function () {
        $user = User::factory()->create();
        $user->createToken('store', ['store']);
        $token = Password::broker()->createToken($user);

        $this->postJson(route('store.auth.reset-password'), [
            'token' => $token, 'email' => $user->email, 'password' => 'new-password',
        ])->assertOk()->assertJsonStructure(['message']);

        expect($user->tokens()->count())->toBe(0);
        loginAs($user, 'new-password')->assertOk();
    });

    it('rejects an invalid reset token', function () {
        $user = User::factory()->create();

        $this->postJson(route('store.auth.reset-password'), [
            'token' => 'invalid', 'email' => $user->email, 'password' => 'new-password',
        ])->assertUnprocessable()->assertJsonValidationErrors(['email'], 'details');
    });
});
