<?php

namespace App\Services\Auth;

use App\Exceptions\ApiException;
use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;

/**
 * Admin panel (owner and staff) login, logout and password reset.
 */
class AdminAuthService
{
    public const TOKEN_NAME = 'admin';

    public const TOKEN_ABILITY = 'admin';

    public function __construct(private readonly LoginThrottle $throttle) {}

    /**
     * Checks the credentials of an owner or staff account, with the same email lock as the store.
     * Store accounts are rejected as wrong credentials; disabled staff get FORBIDDEN, but only
     * after the password matched, so the answer does not reveal the account.
     *
     * @return array{user: User, token: string}
     */
    public function login(string $email, string $password): array
    {
        $email = mb_strtolower(trim($email));
        $throttleKey = 'admin-login:'.$email;

        $this->throttle->ensureNotLocked($throttleKey);

        $user = User::query()->where('email', $email)->first();

        $eligible = $user !== null && $user->isAdminUser();

        if (! $this->throttle->passwordMatches($eligible ? $user->password : null, $password)) {
            $this->throttle->recordFailure($throttleKey);

            throw ValidationException::withMessages(['email' => __('auth.failed')]);
        }

        $this->throttle->clear($throttleKey);

        // T25: a disabled staff member is told the account is blocked (after a correct password).
        if ($user->isDisabled()) {
            throw ApiException::make('ACCOUNT_BLOCKED', 403);
        }

        $user->forceFill(['last_login_at' => now()])->save();

        return ['user' => $user, 'token' => $user->createToken(self::TOKEN_NAME, [self::TOKEN_ABILITY])->plainTextToken];
    }

    public function logout(User $user): void
    {
        $user->currentAccessToken()?->delete();
    }

    /**
     * Sends a reset link to an active owner or staff account. Callers always answer the same way.
     */
    public function sendResetLink(string $email): void
    {
        $user = User::query()->where('email', mb_strtolower(trim($email)))->first();

        if ($user === null || ! $user->isAdminUser() || $user->isDisabled()) {
            return;
        }

        Password::broker()->sendResetLink(['email' => $user->email]);
    }

    /** The password reset (60 minutes), then the staff invitation (48 hours, T25). */
    public const BROKERS = ['users', 'staff_invites'];

    /**
     * Sets a new password from a reset link or a staff invitation and revokes every token. Each
     * broker checks its own tokens table, so a reset token never gets the invitation's lifetime.
     * No access token is returned: the staff member then signs in as usual.
     */
    public function resetPassword(string $email, string $token, string $password): void
    {
        $email = mb_strtolower(trim($email));
        $user = User::query()->where('email', $email)->first();

        if ($user === null || ! $user->isAdminUser()) {
            throw ValidationException::withMessages(['email' => __('passwords.token')]);
        }

        $status = Password::INVALID_TOKEN;

        foreach (self::BROKERS as $broker) {
            $status = Password::broker($broker)->reset(
                ['email' => $email, 'token' => $token, 'password' => $password],
                function (User $user, string $password): void {
                    $user->forceFill(['password' => $password])->save();
                    $user->tokens()->delete();

                    event(new PasswordReset($user));
                },
            );

            if ($status !== Password::INVALID_TOKEN) {
                break;
            }
        }

        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages(['email' => __($status)]);
        }

        // Whichever link was used, neither stays valid.
        foreach (self::BROKERS as $broker) {
            Password::broker($broker)->deleteToken($user);
        }
    }
}
