<?php

use App\Enums\EmailEvent;
use App\Enums\UserStatus;
use App\Mail\TransactionalEmail;
use App\Models\AuditLog;
use App\Models\EmailLog;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    $this->withHeader('Accept-Language', '');
    Mail::fake();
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

    return [$staff, invitationToken($staff)];
}

/**
 * The token in the newest invitation email queued for the staff member.
 */
function invitationToken(User $staff): string
{
    $mail = Mail::queued(TransactionalEmail::class, fn (TransactionalEmail $mail) => $mail->event === EmailEvent::StaffInvite && $mail->hasTo($staff->email))->last();
    parse_str((string) parse_url($mail->data['links']['set_password'], PHP_URL_QUERY), $query);

    return $query['token'];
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
        Mail::assertQueuedCount(1);
        Mail::assertQueued(TransactionalEmail::class, fn (TransactionalEmail $mail) => $mail->event === EmailEvent::StaffInvite
            && $mail->hasTo('sara@example.com')
            && $mail->data['expires_in_hours'] === 48
            && str_starts_with($mail->data['links']['set_password'], config('smartlife.admin_url').'/reset-password?token=')
            && str_contains($mail->data['links']['set_password'], 'email=sara%40example.com'));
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

        Mail::assertQueued(TransactionalEmail::class, fn (TransactionalEmail $mail) => $mail->event === EmailEvent::StaffInvite, 2);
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

describe('a waiting invitation (REQ13)', function () {
    it('changes the email: the old link ends and the new address gets one', function () {
        staffPanel();
        $staff = User::factory()->staff()->create(['password' => null, 'email' => 'ali@gmail.vom']);
        $old = Password::broker('staff_invites')->createToken($staff);

        $this->patchJson(route('admin.staff.update', $staff->id), ['email' => ' Ali@Gmail.com '])
            ->assertOk()->assertJsonPath('data.email', 'ali@gmail.com')->assertJsonPath('data.has_password', false);

        Mail::assertQueued(TransactionalEmail::class, fn (TransactionalEmail $mail) => $mail->hasTo('ali@gmail.com'));
        expect(Password::broker('staff_invites')->tokenExists($staff->fresh(), $old))->toBeFalse()
            ->and(DB::table('staff_invite_tokens')->where('email', 'ali@gmail.vom')->exists())->toBeFalse()
            ->and(AuditLog::query()->where('action', 'staff.email_changed')->sole())
            ->before->toBe(['email' => 'ali@gmail.vom'])->after->toBe(['email' => 'ali@gmail.com']);
    });

    it('changes only the name without a new email', function () {
        staffPanel();
        $staff = User::factory()->staff()->create(['password' => null]);

        $this->patchJson(route('admin.staff.update', $staff->id), ['name' => 'علي', 'email' => $staff->email])->assertOk()->assertJsonPath('data.name', 'علي');
        Mail::assertNothingQueued();
    });

    it('cancels it and frees the email', function () {
        staffPanel();
        $id = $this->postJson(route('admin.staff.store'), ['name' => 'سارة', 'email' => 'sara@example.com'])->assertCreated()->json('data.id');

        $this->deleteJson(route('admin.staff.destroy', $id))->assertNoContent();

        expect(User::query()->find($id))->toBeNull()
            ->and(DB::table('staff_invite_tokens')->count())->toBe(0)
            ->and(EmailLog::query()->where('to_email', 'sara@example.com')->sole()->user_id)->toBeNull()
            ->and(AuditLog::query()->where('action', 'staff.invite_cancelled')->sole()->before)->toEqual(['name' => 'سارة', 'email' => 'sara@example.com']);
        $this->postJson(route('admin.staff.store'), ['name' => 'سارة', 'email' => 'sara@example.com'])->assertCreated();
    });

    it('gives the owner a link that works once, without an email or a trace of it', function () {
        $this->travelTo('2026-12-16 10:00:00');
        staffPanel();
        $staff = User::factory()->staff()->create(['password' => null]);
        $old = Password::broker('staff_invites')->createToken($staff);

        $response = $this->postJson(route('admin.staff.invite-link', $staff->id))->assertOk()->assertJsonPath('data.expires_at', '2026-12-18T10:00:00Z');
        parse_str((string) parse_url($response->json('data.url'), PHP_URL_QUERY), $query);

        Mail::assertNothingQueued();
        expect($response->headers->get('Cache-Control'))->toContain('no-store')
            ->and(Password::broker('staff_invites')->tokenExists($staff, $old))->toBeFalse()
            ->and(AuditLog::query()->where('action', 'staff.invite_link_copied')->sole()->toJson())->not->toContain($query['token'])
            ->and($this->getJson(route('admin.staff.index'))->assertJsonPath('data.0.invite_sent_at', '2026-12-16T10:00:00Z')->assertJsonPath('data.0.invite_expires_at', '2026-12-18T10:00:00Z')->getContent())->not->toContain('token');
        setPassword($staff, $query['token'])->assertSuccessful();
        $this->getJson(route('admin.staff.index'))->assertJsonPath('data.0.invite_sent_at', null);
    });

    it('refuses all three once the password is set', function (string $method, string $route) {
        staffPanel();
        $staff = User::factory()->staff()->create();

        $this->json($method, route($route, $staff->id), ['email' => 'new@example.com'])
            ->assertStatus(409)->assertJsonPath('code', 'STATE_CONFLICT')->assertJsonPath('details.has_password', true);
        expect($staff->fresh())->not->toBeNull()->email->toBe($staff->email);
    })->with([
        'edit' => ['PATCH', 'admin.staff.update'],
        'cancel' => ['DELETE', 'admin.staff.destroy'],
        'link' => ['POST', 'admin.staff.invite-link'],
    ]);
});
