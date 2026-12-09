<?php

namespace App\Services;

use App\Enums\AuditType;
use App\Enums\EmailEvent;
use App\Enums\UserStatus;
use App\Enums\UserType;
use App\Exceptions\ApiException;
use App\Models\User;
use App\Services\Mail\EmailLinks;
use App\Services\Mail\MailService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;

/**
 * Staff accounts, managed by the owner. A new staff member has no password and gets an
 * invitation email (staff.invite, broker staff_invites, 48 hours) after the commit. Disabling revokes every
 * token; staff are never deleted. Every staff member has the same six abilities (Abilities).
 */
class StaffService
{
    public function __construct(
        private readonly MailService $mail,
        private readonly EmailLinks $links,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return Collection<int, User>
     */
    public function list(): Collection
    {
        return User::query()->where('type', UserType::Staff)->latest('id')->get();
    }

    /**
     * A staff account from its id; any other account is not found.
     */
    public function find(int $id): User
    {
        return User::query()->where('type', UserType::Staff)->findOrFail($id);
    }

    public function invite(string $name, string $email, User $owner): User
    {
        $staff = DB::transaction(function () use ($name, $email): User {
            $staff = User::query()->forceCreate([
                'type' => UserType::Staff,
                'status' => UserStatus::Active,
                'name' => $name,
                'email' => $email,
                'password' => null,
            ]);

            $this->audit->log(AuditType::Staff, 'staff.invited', 'staff', null, ['name' => $name, 'email' => $email], $staff->id);
            $this->sendInvitation($staff);

            return $staff;
        });

        return $staff->refresh();
    }

    /**
     * A new link for a staff member who has not set a password yet; the previous link stops working.
     */
    public function resendInvite(User $staff): void
    {
        if ($staff->password !== null) {
            throw ApiException::make('STATE_CONFLICT', 409, ['has_password' => true]);
        }

        DB::transaction(function () use ($staff): void {
            $this->audit->log(AuditType::Staff, 'staff.invite_resent', 'staff', null, null, $staff->id);
            $this->sendInvitation($staff);
        });
    }

    public function disable(User $staff): User
    {
        $this->assertNotOwner($staff);

        DB::transaction(function () use ($staff): void {
            $updated = User::query()->whereKey($staff->id)->where('status', UserStatus::Active)->update([
                'status' => UserStatus::Disabled,
                'updated_at' => now(),
            ]);

            if ($updated !== 1) {
                throw ApiException::make('STATE_CONFLICT', 409, ['status' => UserStatus::Disabled->value]);
            }

            $staff->tokens()->delete();
            $this->audit->log(AuditType::Staff, 'staff.disabled', 'staff', ['status' => UserStatus::Active->value], ['status' => UserStatus::Disabled->value], $staff->id);
        });

        return $staff->refresh();
    }

    public function enable(User $staff): User
    {
        DB::transaction(function () use ($staff): void {
            $updated = User::query()->whereKey($staff->id)->where('status', UserStatus::Disabled)->update([
                'status' => UserStatus::Active,
                'updated_at' => now(),
            ]);

            if ($updated !== 1) {
                throw ApiException::make('STATE_CONFLICT', 409, ['status' => $staff->refresh()->status->value]);
            }

            $this->audit->log(AuditType::Staff, 'staff.enabled', 'staff', ['status' => UserStatus::Disabled->value], ['status' => UserStatus::Active->value], $staff->id);
        });

        return $staff->refresh();
    }

    /**
     * The owner can never be disabled (422), whatever the route gave.
     */
    private function assertNotOwner(User $user): void
    {
        if ($user->type === UserType::Owner) {
            throw ValidationException::withMessages(['id' => __('staff.cannot_disable_owner')]);
        }
    }

    /**
     * Creates the token (replacing any previous one) and mails the link.
     */
    private function sendInvitation(User $staff): void
    {
        $token = Password::broker('staff_invites')->createToken($staff);

        $this->mail->send(EmailEvent::StaffInvite, $staff, [
            'links' => ['set_password' => $this->links->staffInvite($staff, $token)],
            'expires_in_hours' => 48,
        ]);
    }
}
