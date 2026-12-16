<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * The store user's own profile, email and password ("My account"), and the email change the
 * panel makes for a store account.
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
     *
     * @return int How many other sessions were signed out
     */
    public function changePassword(User $user, string $currentPassword, string $newPassword, string $wrongPassword = 'validation.current_password'): int
    {
        $this->checkPassword($user, $currentPassword, $wrongPassword);

        $user->forceFill(['password' => $newPassword])->save();

        $currentTokenId = $user->currentAccessToken()?->getKey();

        return $user->tokens()->when($currentTokenId, fn ($query) => $query->whereKeyNot($currentTokenId))->delete();
    }

    /**
     * The user's own email change: the current password is asked, as for the password.
     */
    public function changeEmail(User $user, string $currentPassword, string $email): User
    {
        $this->checkPassword($user, $currentPassword);

        return $this->replaceEmail($user, $email);
    }

    /**
     * Sets the email (unique, checked by the request) and drops any reset link sent to the old
     * one, so a link in the old mailbox cannot take the account over.
     */
    public function replaceEmail(User $user, string $email): User
    {
        $old = $user->email;

        if ($old !== $email) {
            $user->forceFill(['email' => $email])->save();
            DB::table(config('auth.passwords.users.table'))->where('email', $old)->delete();
        }

        return $user;
    }

    private function checkPassword(User $user, string $currentPassword, string $message = 'validation.current_password'): void
    {
        if ($user->password === null || ! Hash::check($currentPassword, $user->password)) {
            throw ValidationException::withMessages(['current_password' => __($message)]);
        }
    }
}
