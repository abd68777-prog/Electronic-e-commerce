<?php

namespace App\Services;

use App\Enums\AuditType;
use App\Enums\UserStatus;
use App\Exceptions\ApiException;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Blocking store accounts. A blocked user loses every token at once and gets 403 ACCOUNT_BLOCKED
 * on login; existing orders stay as they are and the reason is never shown to them. Unblocking
 * makes the account active again; a trader profile keeps its status throughout. Admin accounts
 * cannot be blocked here (422). Both are conditional updates: blocking a blocked account or
 * unblocking an active one is 409 STATE_CONFLICT.
 */
class UserBlockService
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function block(User $user, string $reason, User $actor): User
    {
        $this->assertStoreUser($user);

        DB::transaction(function () use ($user, $reason, $actor): void {
            $updated = User::query()
                ->whereKey($user->id)
                ->where('status', '!=', UserStatus::Blocked)
                ->update([
                    'status' => UserStatus::Blocked,
                    'blocked_reason' => $reason,
                    'blocked_by' => $actor->id,
                    'blocked_at' => now(),
                    'updated_at' => now(),
                ]);

            if ($updated !== 1) {
                throw ApiException::make('STATE_CONFLICT', 409, ['status' => UserStatus::Blocked->value]);
            }

            $user->tokens()->delete();

            $this->audit->log(AuditType::Customer, 'customer.blocked', 'user', ['status' => $user->status->value], [
                'status' => UserStatus::Blocked->value,
                'blocked_reason' => $reason,
            ], $user->id);
        });

        return $user->refresh();
    }

    public function unblock(User $user, User $actor): User
    {
        $this->assertStoreUser($user);

        DB::transaction(function () use ($user): void {
            $updated = User::query()
                ->whereKey($user->id)
                ->where('status', UserStatus::Blocked)
                ->update([
                    'status' => UserStatus::Active,
                    'blocked_reason' => null,
                    'blocked_by' => null,
                    'blocked_at' => null,
                    'updated_at' => now(),
                ]);

            if ($updated !== 1) {
                throw ApiException::make('STATE_CONFLICT', 409, ['status' => $user->refresh()->status->value]);
            }

            $this->audit->log(AuditType::Customer, 'customer.unblocked', 'user', [
                'status' => UserStatus::Blocked->value,
                'blocked_reason' => $user->blocked_reason,
            ], ['status' => UserStatus::Active->value], $user->id);
        });

        return $user->refresh();
    }

    private function assertStoreUser(User $user): void
    {
        if (! $user->isStoreUser()) {
            throw ValidationException::withMessages(['user' => __('customers.cannot_block_admin')]);
        }
    }
}
