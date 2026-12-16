<?php

namespace App\Services;

use App\Enums\AuditType;
use App\Enums\EmailEvent;
use App\Enums\UserStatus;
use App\Enums\UserType;
use App\Exceptions\ApiException;
use App\Models\AuditLog;
use App\Models\EmailLog;
use App\Models\User;
use App\Services\Mail\EmailLinks;
use App\Services\Mail\MailService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;

/**
 * Staff accounts, managed by the owner. A new staff member has no password and gets an
 * invitation email (staff.invite, broker staff_invites, 48 hours) after the commit. Disabling revokes every
 * token. Staff who worked are never deleted; an invitation nobody used can be corrected or cancelled. Every staff member has the same six abilities (Abilities).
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
        return $this->staff()->latest('id')->get();
    }

    /**
     * A staff account from its id; any other account is not found.
     */
    public function find(int $id): User
    {
        return $this->staff()->findOrFail($id);
    }

    /**
     * Staff accounts with invite_sent_at: when the invitation link in force was made (by email or to
     * copy). Null once the password is set, since the link is gone.
     *
     * @return Builder<User>
     */
    private function staff(): Builder
    {
        return User::query()
            ->where('type', UserType::Staff)
            ->select('users.*')
            ->addSelect(['invite_sent_at' => DB::table(config('auth.passwords.staff_invites.table'))
                ->select('created_at')
                ->whereColumn('email', 'users.email')
                ->limit(1),
            ])
            ->withCasts(['invite_sent_at' => 'datetime']);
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

        return $this->find($staff->id);
    }

    /**
     * A new link for a staff member who has not set a password yet; the previous link stops working.
     */
    public function resendInvite(User $staff): void
    {
        DB::transaction(function () use ($staff): void {
            $staff = $this->lockInvited($staff);
            $this->audit->log(AuditType::Staff, 'staff.invite_resent', 'staff', null, null, $staff->id);
            $this->sendInvitation($staff);
        });
    }

    /**
     * Corrects an invitation nobody used yet. A new email ends the old link and gets its own.
     *
     * @param  array{name?: string, email?: string}  $data
     */
    public function updateInvited(User $staff, array $data): User
    {
        DB::transaction(function () use ($staff, $data): void {
            $staff = $this->lockInvited($staff);
            $oldEmail = $staff->email;
            $staff->fill(['name' => $data['name'] ?? $staff->name]);
            $staff->forceFill(['email' => $data['email'] ?? $staff->email]);
            $emailChanged = $staff->isDirty('email');

            if ($emailChanged) {
                $this->endLinks($oldEmail);
            }

            $staff->save();
            [$before, $after] = $this->audit->changes($staff, ['name', 'email']);

            if ($after !== []) {
                $this->audit->log(AuditType::Staff, $emailChanged ? 'staff.email_changed' : 'staff.updated', 'staff', $before, $after, $staff->id);
            }

            if ($emailChanged) {
                $this->sendInvitation($staff);
            }
        });

        return $this->find($staff->id);
    }

    /**
     * Deletes the account of an invitation nobody used: no password, never signed in and nothing in
     * the audit log as an actor. Its email log rows stay, without the account.
     */
    public function cancelInvite(User $staff): void
    {
        DB::transaction(function () use ($staff): void {
            $staff = $this->lockInvited($staff);

            if ($staff->last_login_at !== null || AuditLog::query()->where('actor_id', $staff->id)->exists()) {
                throw ApiException::make('STATE_CONFLICT', 409, ['has_history' => true]);
            }

            $this->endLinks($staff->email);
            EmailLog::query()->where('user_id', $staff->id)->update(['user_id' => null]);
            $staff->delete();
            $this->audit->log(AuditType::Staff, 'staff.invite_cancelled', 'staff', ['name' => $staff->name, 'email' => $staff->email], null, $staff->id);
        });
    }

    /**
     * A new set-password link for the owner to send by hand; the previous one stops working. Whoever
     * has it can set the account's password, so it is returned once and never logged or listed.
     *
     * @return array{url: string, expires_at: string}
     */
    public function inviteLink(User $staff): array
    {
        return DB::transaction(function () use ($staff): array {
            $staff = $this->lockInvited($staff);
            $url = $this->links->staffInvite($staff, Password::broker('staff_invites')->createToken($staff));
            $this->audit->log(AuditType::Staff, 'staff.invite_link_copied', 'staff', null, null, $staff->id);

            return ['url' => $url, 'expires_at' => now()->addMinutes(self::inviteMinutes())->toIso8601ZuluString()];
        });
    }

    /** How long an invitation link works. */
    public static function inviteMinutes(): int
    {
        return (int) config('auth.passwords.staff_invites.expire');
    }

    /**
     * The account locked, when it still waits for its first password; 409 otherwise.
     */
    private function lockInvited(User $staff): User
    {
        $staff = User::query()->lockForUpdate()->findOrFail($staff->id);

        if ($staff->password !== null) {
            throw ApiException::make('STATE_CONFLICT', 409, ['has_password' => true]);
        }

        return $staff;
    }

    /**
     * Ends the invitation and any reset link sent to this address.
     */
    private function endLinks(string $email): void
    {
        foreach (['staff_invites', 'users'] as $broker) {
            DB::table(config("auth.passwords.{$broker}.table"))->where('email', $email)->delete();
        }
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

        return $this->find($staff->id);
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

        return $this->find($staff->id);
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
            'expires_in_hours' => intdiv(self::inviteMinutes(), 60),
        ]);
    }
}
