<?php

use App\Enums\EmailEvent;
use App\Enums\UserStatus;
use App\Enums\UserType;
use App\Mail\TransactionalEmail;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    $this->withHeader('Accept-Language', '');
});

function adminLogin(User $user, string $password = 'password'): TestResponse
{
    return test()->postJson(route('admin.auth.login'), ['email' => $user->email, 'password' => $password]);
}

function adminToken(User $user): string
{
    return $user->createToken('admin', ['admin'])->plainTextToken;
}

describe('POST /admin/auth/login', function () {
    it('returns an admin token for the owner and staff and records the login time', function (UserType $type) {
        $user = User::factory()->create(['type' => $type]);

        adminLogin($user)->assertOk()
            ->assertJsonPath('data.user.id', $user->id)
            ->assertJsonPath('data.user.type', $type->value)
            ->assertJsonStructure(['data' => ['token', 'user' => ['id', 'name', 'email', 'type', 'abilities']]]);

        expect($user->fresh()->last_login_at)->not->toBeNull()
            ->and($user->tokens()->sole()->abilities)->toBe(['admin']);
    })->with([UserType::Owner, UserType::Staff]);

    it('rejects customers and traders as wrong credentials', function (UserType $type) {
        adminLogin(User::factory()->create(['type' => $type]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email'], 'details');
    })->with([UserType::Customer, UserType::Trader]);

    it('rejects a disabled staff member with ACCOUNT_BLOCKED (T25)', function () {
        $staff = User::factory()->staff()->create(['status' => UserStatus::Disabled]);

        adminLogin($staff)->assertForbidden()->assertJsonPath('code', 'ACCOUNT_BLOCKED');
        expect($staff->tokens()->count())->toBe(0);
    });

    it('locks the email for 15 minutes after 5 failed attempts', function () {
        $owner = User::factory()->owner()->create();

        foreach (range(1, 5) as $attempt) {
            adminLogin($owner, 'wrong-password')->assertUnprocessable();
        }

        adminLogin($owner)->assertTooManyRequests()
            ->assertJsonPath('code', 'LOGIN_THROTTLED')
            ->assertHeader('Retry-After');
    });
});

describe('admin.auth middleware', function () {
    it('returns the abilities of the current user from /admin/me', function (UserType $type, int $count) {
        $user = User::factory()->create(['type' => $type]);

        $this->withToken(adminToken($user))->getJson(route('admin.me'))
            ->assertOk()
            ->assertJsonPath('data.email', $user->email)
            ->assertJsonCount($count, 'data.abilities');
    })->with([
        'owner' => [UserType::Owner, 16],
        'staff' => [UserType::Staff, 6],
    ]);

    it('revokes every token of a staff member disabled after login', function () {
        $staff = User::factory()->staff()->create();
        $token = adminToken($staff);
        adminToken($staff);
        $staff->update(['status' => UserStatus::Disabled]);

        $this->withToken($token)->getJson(route('admin.me'))
            ->assertForbidden()
            ->assertJsonPath('code', 'ACCOUNT_BLOCKED');

        expect($staff->tokens()->count())->toBe(0);
    });

    it('forbids a store token on admin routes', function () {
        $token = User::factory()->create()->createToken('store', ['store'])->plainTextToken;

        $this->withToken($token)->getJson(route('admin.me'))->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
    });

    it('forbids an admin token on store routes', function () {
        $this->withToken(adminToken(User::factory()->owner()->create()))
            ->postJson(route('store.auth.logout'))
            ->assertForbidden()
            ->assertJsonPath('code', 'FORBIDDEN');
    });

    it('logs out the current admin token', function () {
        $staff = User::factory()->staff()->create();

        $this->withToken(adminToken($staff))->postJson(route('admin.auth.logout'))->assertNoContent();
        expect($staff->tokens()->count())->toBe(0);
    });

    it('checks route abilities through their Gate', function (UserType $type, int $status) {
        Route::middleware(['api', 'admin.auth', 'can:settings.manage'])->get('api/v1/admin/__settings', fn () => ['ok' => true]);

        $this->withToken(adminToken(User::factory()->create(['type' => $type])))
            ->getJson('api/v1/admin/__settings')
            ->assertStatus($status);
    })->with([
        'staff lacks settings.manage' => [UserType::Staff, 403],
        'owner has it' => [UserType::Owner, 200],
    ]);
});

describe('admin password reset', function () {
    it('answers forgot-password the same way and links to the admin panel', function () {
        Mail::fake();
        $staff = User::factory()->staff()->create();

        $existing = $this->postJson(route('admin.auth.forgot-password'), ['email' => $staff->email]);
        $missing = $this->postJson(route('admin.auth.forgot-password'), ['email' => 'nobody@example.com']);

        $existing->assertStatus(202);
        expect($missing->status())->toBe(202)->and($missing->json())->toBe($existing->json());

        Mail::assertQueued(TransactionalEmail::class, fn (TransactionalEmail $mail) => $mail->event === EmailEvent::PasswordReset
            && $mail->hasTo($staff->email)
            && str_starts_with($mail->data['links']['reset'], config('smartlife.admin_url').'/reset-password?token='));
        Mail::assertQueuedCount(1);
    });

    it('does not send an admin reset link to a store account or disabled staff', function (Closure $user) {
        Mail::fake();

        $this->postJson(route('admin.auth.forgot-password'), ['email' => $user()->email])->assertStatus(202);

        Mail::assertNothingQueued();
    })->with([
        'customer' => fn () => User::factory()->create(),
        'disabled staff' => fn () => User::factory()->staff()->create(['status' => UserStatus::Disabled]),
    ]);

    it('sets the new password and revokes every token', function () {
        $owner = User::factory()->owner()->create();
        adminToken($owner);

        $this->postJson(route('admin.auth.reset-password'), [
            'token' => Password::broker()->createToken($owner), 'email' => $owner->email, 'password' => 'new-password',
        ])->assertOk()->assertJsonStructure(['message']);

        expect($owner->tokens()->count())->toBe(0);
        adminLogin($owner, 'new-password')->assertOk();
    });

    it('rejects a reset for a store account', function () {
        $customer = User::factory()->create();

        $this->postJson(route('admin.auth.reset-password'), [
            'token' => Password::broker()->createToken($customer), 'email' => $customer->email, 'password' => 'new-password',
        ])->assertUnprocessable()->assertJsonValidationErrors(['email'], 'details');
    });
});
