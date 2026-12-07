<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * The store user's own profile and password ("My account").
 */
class AccountService
{
    /**
     * Updates the name, phone and email language. The email is not changed here.
     *
     * @param  array{name?: string, phone?: string|null, locale?: string}  $data
     */
    public function updateProfile(User $user, array $data): User
    {
        $user->update(array_intersect_key($data, array_flip(['name', 'phone', 'locale'])));

        return $user;
    }

    /**
     * Sets a new password after checking the current one, and revokes every other token
     * of the user; the token of this request stays valid.
     */
    public function changePassword(User $user, string $currentPassword, string $newPassword): void
    {
        if ($user->password === null || ! Hash::check($currentPassword, $user->password)) {
            throw ValidationException::withMessages(['current_password' => __('validation.current_password')]);
        }

        $user->forceFill(['password' => $newPassword])->save();

        $currentTokenId = $user->currentAccessToken()?->getKey();

        $user->tokens()->when($currentTokenId, fn ($query) => $query->whereKeyNot($currentTokenId))->delete();
    }
}
