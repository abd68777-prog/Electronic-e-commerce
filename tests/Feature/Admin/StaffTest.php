<?php

use App\Enums\UserStatus;
use App\Models\User;
use App\Notifications\StaffInvitation;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    $this->withHeader('Accept-Language', '');
    Notification::fake();
});

function staffPanel(string $type = 'owner'): User
{
    app('auth')->forgetGuards();
    $admin = User::query()->where('type', $type)->first() ?? User::factory()->{$type}()->create();
    test()->withToken($admin->createToken('admin', ['admin'])->plainTextToken);

    return $admin;
}

/**
 * Invites a staff member and returns them with the token of the link they received.
 *
 * @return array{0: User, 1: string}
 */
function invitedStaff(string $email = 'sara@example.com'): array
{
    staffPanel();
    test()->postJson(route('admin.staff.store'), ['name' => 'سارة', 'email' => $email])->assertCreated();
    $staff = User::query()->where('email', $email)->sole();
    $token = null;
    Notification::assertSentTo($staff, StaffInvitation::class, function (StaffInvitation $notification) use (&$token) {
        $token = $notification->token;

        return true;
    });

    return [$staff, $token];
}

function setPassword(User $staff, string $token, string $password = 'new-password-1'): TestResponse
{
    app('auth')->forgetGuards();

    return test()->withToken('')->postJson(route('admin.auth.reset-password'), [
        'email' => $staff->email, 'token' => $token, 'password' => $password, 'password_confirmation' => $password,
    ]);
}

describe('invite', function () {
    it('adds a staff member without a password and mails a 48-hour link to the panel', function () {
        staffPanel();

        $this->postJson(route('admin.staff.store'), ['name' => 'سارة', 'email' => ' Sara@Example.com '])
            ->assertCreated()
            ->assertJsonPath('data.email', 'sara@example.com')
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.has_password', false)
            ->assertJsonPath('data.last_login_at', null);

        $staff = User::query()->where('email', 'sara@example.com')->sole();
        expect($staff->type->value)->toBe('staff')->and($staff->password)->toBeNull();
        Notification::assertSentToTimes($staff, StaffInvitation::class, 1);
        Notification::assertSentTo($staff, StaffInvitation::class, fn (StaffInvitation $notification) => str_starts_with(
            $notification->url($staff),
            config('smartlife.admin_url').'/reset-password?token=',
        ) && str_contains($notification->url($staff), 'email=sara%40example.com'));
    });

    it('lets the staff member set a password, then sign in with the six staff abilities', function () {
        [$staff, $token] = invitedStaff();

        setPassword($staff, $token)->assertOk();

        $this->postJson(route('admin.auth.login'), ['email' => $staff->email, 'password' => 'new-password-1'])
            ->assertOk()
            ->assertJsonCount(6, 'data.user.abilities');

        staffPanel();
        $this->getJson(route('admin.staff.index'))->assertJsonPath('data.0.has_password', true);
    });

    it('keeps the invitation 48 hours, but a reset link only 60 minutes', function () {
        [$staff, $token] = invitedStaff();

        $this->travel(47)->hours();
        setPassword($staff, $token)->assertOk();

        [$late, $lateToken] = invitedStaff('late@example.com');
        $this->travel(49)->hours();
        setPassword($late, $lateToken)->assertUnprocessable()->assertJsonPath('code', 'VALIDATION_FAILED');

        $reset = Password::broker()->createToken($staff);
        $this->travel(61)->minutes();
        setPassword($staff, $reset, 'another-password')->assertUnprocessable();
    });

    it('refuses an email any account already has', function () {
        staffPanel();
        $customer = User::factory()->customer()->create();

        $this->postJson(route('admin.staff.store'), ['name' => 'سارة', 'email' => strtoupper($customer->email)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email'], 'details');
    });

    it('is for the owner only', function () {
        staffPanel('staff');

        $this->getJson(route('admin.staff.index'))->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
        $this->postJson(route('admin.staff.store'), ['name' => 'x', 'email' => 'x@example.com'])->assertForbidden();
    });
});

describe('resend invite', function () {
    it('sends a new link and the previous one stops working', function () {
        [$staff, $first] = invitedStaff();

        $this->postJson(route('admin.staff.resend-invite', $staff->id))->assertStatus(202)->assertJsonStructure(['message']);

        Notification::assertSentToTimes($staff, StaffInvitation::class, 2);
        setPassword($staff, $first)->assertUnprocessable();
    });

    it('refuses a staff member who already set a password', function () {
        staffPanel();
        $staff = User::factory()->staff()->create();

        $this->postJson(route('admin.staff.resend-invite', $staff->id))->assertConflict()->assertJsonPath('code', 'STATE_CONFLICT');
    });
});

describe('disable and enable', function () {
    it('revokes every token at once and blocks the next login', function () {
        $staff = User::factory()->staff()->create();
        $token = $staff->createToken('admin', ['admin'])->plainTextToken;
        staffPanel();

        $this->postJson(route('admin.staff.disable', $staff->id))
            ->assertOk()
            ->assertJsonPath('data.status', 'disabled');

        expect($staff->tokens()->count())->toBe(0);
        app('auth')->forgetGuards();
        $this->withToken($token)->getJson(route('admin.me'))->assertUnauthorized();
        $this->withToken('')->postJson(route('admin.auth.login'), ['email' => $staff->email, 'password' => 'password'])
            ->assertForbidden()
            ->assertJsonPath('code', 'ACCOUNT_BLOCKED');
    });

    it('refuses to disable twice or to enable an active account', function () {
        staffPanel();
        $staff = User::factory()->staff()->create();

        $this->postJson(route('admin.staff.enable', $staff->id))->assertConflict();
        $this->postJson(route('admin.staff.disable', $staff->id))->assertOk();
        $this->postJson(route('admin.staff.disable', $staff->id))->assertConflict()->assertJsonPath('code', 'STATE_CONFLICT');
    });

    it('enables a disabled staff member, who signs in again', function () {
        staffPanel();
        $staff = User::factory()->staff()->create(['status' => UserStatus::Disabled]);

        $this->postJson(route('admin.staff.enable', $staff->id))->assertOk()->assertJsonPath('data.status', 'active');

        app('auth')->forgetGuards();
        $this->withToken('')->postJson(route('admin.auth.login'), ['email' => $staff->email, 'password' => 'password'])->assertOk();
    });

    it('cannot disable the owner, and does not find other accounts', function () {
        $owner = staffPanel();

        $this->postJson(route('admin.staff.disable', $owner->id))->assertUnprocessable();
        $this->postJson(route('admin.staff.disable', User::factory()->customer()->create()->id))->assertNotFound();
        expect($owner->fresh()->status)->toBe(UserStatus::Active);
    });
});
