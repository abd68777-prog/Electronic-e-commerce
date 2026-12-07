<?php

namespace App\Services\Auth;

use App\Enums\TraderSource;
use App\Enums\TraderStatus;
use App\Enums\UserStatus;
use App\Enums\UserType;
use App\Events\TraderApplied;
use App\Exceptions\ApiException;
use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Store (customer and trader) registration, login, logout and password reset.
 */
class StoreAuthService
{
    public const TOKEN_NAME = 'store';

    public const TOKEN_ABILITY = 'store';

    /** Failed logins allowed per email before it is locked. */
    public const MAX_LOGIN_ATTEMPTS = 5;

    /** How long an email stays locked after too many failed logins, in seconds. */
    public const LOGIN_LOCK_SECONDS = 15 * 60;

    /**
     * Creates a customer, or a trader with a pending application, and returns a store token.
     *
     * @param  array<string, mixed>  $data  Validated RegisterRequest data
     * @return array{user: User, token: string}
     */
    public function register(array $data, ?UploadedFile $crImage = null): array
    {
        $user = DB::transaction(function () use ($data, $crImage): User {
            $isTrader = $data['type'] === UserType::Trader->value;

            $user = User::create([
                'name' => $data['name'],
                'email' => $data['email'],
                'phone' => $data['phone'] ?? null,
                'password' => $data['password'],
                'type' => $isTrader ? UserType::Trader : UserType::Customer,
                'status' => UserStatus::Active,
                'locale' => $data['locale'] ?? app()->getLocale(),
            ]);

            if ($isTrader) {
                $profile = $user->traderProfile()->create([
                    'shop_name' => $data['shop_name'],
                    'governorate_id' => $data['governorate_id'],
                    'district_id' => $data['district_id'] ?? null,
                    'district_other' => isset($data['district_id']) ? null : ($data['district_other'] ?? null),
                    'address' => $data['address'],
                    'cr_image_path' => $crImage ? $this->storeCrImage($user, $crImage) : null,
                    'status' => TraderStatus::Pending,
                    'source' => TraderSource::Signup,
                    'submitted_at' => now(),
                ]);

                $profile->statusHistory()->create([
                    'from_status' => null,
                    'to_status' => TraderStatus::Pending,
                    'actor_id' => $user->id,
                ]);

                TraderApplied::dispatch($profile, false);
            }

            return $user;
        });

        return ['user' => $user, 'token' => $this->issueToken($user)];
    }

    /**
     * Checks the credentials of a store account. Five failed attempts lock the email for 15 minutes,
     * even for the correct password; a successful login clears the counter. Admin accounts are
     * rejected as wrong credentials so the endpoint does not reveal them.
     *
     * @return array{user: User, token: string}
     */
    public function login(string $email, string $password): array
    {
        $email = mb_strtolower(trim($email));
        $throttleKey = 'store-login:'.$email;

        if (RateLimiter::tooManyAttempts($throttleKey, self::MAX_LOGIN_ATTEMPTS)) {
            $retryAfter = RateLimiter::availableIn($throttleKey);

            throw ApiException::make('LOGIN_THROTTLED', 429, ['retry_after' => $retryAfter], ['Retry-After' => $retryAfter]);
        }

        $user = User::query()->where('email', $email)->first();

        if ($user === null || ! $user->isStoreUser() || $user->password === null || ! Hash::check($password, $user->password)) {
            RateLimiter::hit($throttleKey, self::LOGIN_LOCK_SECONDS);

            throw ValidationException::withMessages(['email' => __('auth.failed')]);
        }

        RateLimiter::clear($throttleKey);

        if ($user->isBlocked()) {
            throw ApiException::make('ACCOUNT_BLOCKED', 403);
        }

        $user->forceFill(['last_login_at' => now()])->save();

        return ['user' => $user, 'token' => $this->issueToken($user)];
    }

    public function logout(User $user): void
    {
        $user->currentAccessToken()?->delete();
    }

    /**
     * Sends a reset link to a store account. Callers always answer the same way, whether or not
     * the email exists, so the endpoint cannot be used to find accounts.
     */
    public function sendResetLink(string $email): void
    {
        $user = User::query()->where('email', mb_strtolower(trim($email)))->first();

        if ($user === null || ! $user->isStoreUser() || $user->isBlocked()) {
            return;
        }

        Password::broker()->sendResetLink(['email' => $user->email]);
    }

    /**
     * Sets a new password from a reset link and revokes every token of the user.
     */
    public function resetPassword(string $email, string $token, string $password): void
    {
        $email = mb_strtolower(trim($email));
        $user = User::query()->where('email', $email)->first();

        if ($user === null || ! $user->isStoreUser()) {
            throw ValidationException::withMessages(['email' => __('passwords.token')]);
        }

        $status = Password::broker()->reset(
            ['email' => $email, 'token' => $token, 'password' => $password],
            function (User $user, string $password): void {
                $user->forceFill(['password' => $password])->save();
                $user->tokens()->delete();

                event(new PasswordReset($user));
            },
        );

        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages(['email' => __($status)]);
        }
    }

    private function issueToken(User $user): string
    {
        return $user->createToken(self::TOKEN_NAME, [self::TOKEN_ABILITY])->plainTextToken;
    }

    private function storeCrImage(User $user, UploadedFile $image): string
    {
        $extension = $image->guessExtension() ?? $image->getClientOriginalExtension();

        return $image->storeAs("trader-docs/{$user->id}", Str::uuid().'.'.$extension, ['disk' => 'local']);
    }
}
