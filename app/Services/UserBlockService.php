<?php

namespace App\Services;

use App\Enums\UserStatus;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Blocking store accounts. A blocked user loses every token at once and gets 403 ACCOUNT_BLOCKED
 * on login; existing orders stay as they are and the reason is never shown to them. Admin
 * accounts cannot be blocked here (422). Unblocking and the customer routes come with T22.
 */
class UserBlockService
{
    public function block(User $user, string $reason, User $actor): User
    {
        if (! $user->isStoreUser()) {
            throw ValidationException::withMessages(['user' => __('customers.cannot_block_admin')]);
        }

        DB::transaction(function () use ($user, $reason, $actor): void {
            $user->forceFill([
                'status' => UserStatus::Blocked,
                'blocked_reason' => $reason,
                'blocked_by' => $actor->id,
                'blocked_at' => now(),
            ])->save();

            $user->tokens()->delete();

            // TODO(T28): audit customer.blocked.
        });

        return $user;
    }
}
