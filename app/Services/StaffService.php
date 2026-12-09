<?php

namespace App\Services;

use App\Enums\UserStatus;
use App\Enums\UserType;
use App\Exceptions\ApiException;
use App\Models\User;
use App\Notifications\StaffInvitation;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;

/**
 * Staff accounts, managed by the owner. A new staff member has no password and gets an
 * invitation link (broker staff_invites, 48 hours) after the commit. Disabling revokes every
 * token; staff are never deleted. Every staff member has the same six abilities (Abilities).
 */
class StaffService
{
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
        $staff = DB::transaction(fn (): User => User::query()->forceCreate([
            'type' => UserType::Staff,
            'status' => UserStatus::Active,
            'name' => $name,
            'email' => $email,
            'password' => null,
        ]));

        // TODO(T28): audit staff.invited by $owner.
        $this->sendInvitation($staff);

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

        // TODO(T28): audit staff.invite_resent.
        $this->sendInvitation($staff);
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
        });

        // TODO(T28): audit staff.disabled.
        return $staff->refresh();
    }

    public function enable(User $staff): User
    {
        $updated = User::query()->whereKey($staff->id)->where('status', UserStatus::Disabled)->update([
            'status' => UserStatus::Active,
            'updated_at' => now(),
        ]);

        if ($updated !== 1) {
            throw ApiException::make('STATE_CONFLICT', 409, ['status' => $staff->refresh()->status->value]);
        }

        // TODO(T28): audit staff.enabled.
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
        $staff->notify(new StaffInvitation(Password::broker('staff_invites')->createToken($staff)));
    }
}
