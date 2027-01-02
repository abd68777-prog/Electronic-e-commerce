<?php

namespace App\Services\Auth;

use App\Enums\AuditType;
use App\Enums\UserStatus;
use App\Enums\UserType;
use App\Exceptions\ApiException;
use App\Models\User;
use App\Services\AccountService;
use App\Services\AuditLogger;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Admin panel (owner and staff) login, logout, password change and reset.
 */
class AdminAuthService
{
    public const TOKEN_NAME = 'admin';

    public const TOKEN_ABILITY = 'admin';

    public function __construct(
        private readonly LoginThrottle $throttle,
        private readonly AccountService $account,
        private readonly AuditLogger $audit,
    ) {}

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

        $expiresAt = now()->addDays(config('smartlife.admin_token_days'));

        return ['user' => $user, 'token' => $user->createToken(self::TOKEN_NAME, [self::TOKEN_ABILITY], $expiresAt)->plainTextToken];
    }

    /**
     * A new owner account, from the server only (no route makes one): every ability, and a random
     * password returned once, never stored in clear. An email any account uses already is refused
     * and that account is left as it is. Audited with no actor (the system).
     *
     * @return array{email: string, password: string}
     *
     * @throws ValidationException
     */
    public function createOwner(string $email, ?string $name = null): array
    {
        $email = mb_strtolower(trim($email));
        $name = trim((string) $name);

        Validator::make(['email' => $email, 'name' => $name], [
            'email' => ['required', 'string', 'email', 'max:190', Rule::unique('users', 'email')],
            'name' => ['nullable', 'string', 'max:100'],
        ], [
            'email.email' => 'This is not a valid email.',
            'email.unique' => 'An account uses this email already.',
        ])->validate();

        $name = $name === '' ? Str::limit(Str::before($email, '@'), 100, '') : $name;
        $password = Str::password(20, symbols: false);

        DB::transaction(function () use ($email, $name, $password): void {
            $owner = User::query()->create([
                'name' => $name,
                'email' => $email,
                'password' => $password,
                'type' => UserType::Owner,
                'status' => UserStatus::Active,
                'locale' => 'ar',
            ]);
            $this->audit->log(AuditType::Staff, 'account.owner_created', 'staff', null, ['name' => $name, 'email' => $email], $owner->id);
        });

        return ['email' => $email, 'password' => $password];
    }

    /**
     * Recovery from the server when an owner cannot sign in or receive email: a new random
     * password (returned once, never stored in clear), every session signed out, the login lock
     * cleared. Audited with no actor (the system). The email is needed only when there are several
     * owners. Null when there is no owner account.
     *
     * @return array{email: string, password: string}|null
     *
     * @throws ValidationException when the email is no owner's, or is missing with several owners
     */
    public function resetOwnerPassword(?string $email = null): ?array
    {
        $owners = User::query()->where('type', UserType::Owner)->oldest('id')->get();

        if ($owners->isEmpty()) {
            return null;
        }

        $owner = $email === null
            ? ($owners->count() === 1 ? $owners->first() : null)
            : $owners->firstWhere('email', mb_strtolower(trim($email)));

        if ($owner === null) {
            throw ValidationException::withMessages([
                'email' => 'Give the email of one of the owners: '.$owners->pluck('email')->implode(', '),
            ]);
        }

        $password = Str::password(20, symbols: false);

        DB::transaction(function () use ($owner, $password): void {
            $owner->forceFill(['password' => $password])->save();
            $owner->tokens()->delete();
            $this->audit->log(AuditType::Staff, 'account.password_reset_by_server', 'staff', null, null, $owner->id);
        });

        $this->throttle->clear('admin-login:'.$owner->email);

        return ['email' => $owner->email, 'password' => $password];
    }

    /**
     * The signed-in owner or staff member changes their own password (the current one is asked).
     * Their other sessions are signed out; this one stays.
     */
    public function changePassword(User $user, string $currentPassword, string $newPassword): int
    {
        return DB::transaction(function () use ($user, $currentPassword, $newPassword): int {
            $revoked = $this->account->changePassword($user, $currentPassword, $newPassword, 'staff.current_password_wrong');
            $this->audit->log(AuditType::Staff, 'account.password_changed', 'staff', null, null, $user->id);

            return $revoked;
        });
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
