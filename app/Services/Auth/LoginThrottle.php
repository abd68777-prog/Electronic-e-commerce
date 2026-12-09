<?php

namespace App\Services\Auth;

use App\Exceptions\ApiException;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Locks an email after too many failed logins: five failures lock it for 15 minutes,
 * even for the correct password. Store and admin logins use separate keys.
 */
class LoginThrottle
{
    /** Failed logins allowed per email before it is locked. */
    public const MAX_ATTEMPTS = 5;

    /** How long an email stays locked after too many failed logins, in seconds. */
    public const LOCK_SECONDS = 15 * 60;

    /**
     * @throws ApiException LOGIN_THROTTLED (429) while the key is locked
     */
    public function ensureNotLocked(string $key): void
    {
        if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
            $retryAfter = RateLimiter::availableIn($key);

            throw ApiException::make('LOGIN_THROTTLED', 429, ['retry_after' => $retryAfter], ['Retry-After' => $retryAfter]);
        }
    }

    public function recordFailure(string $key): void
    {
        RateLimiter::hit($key, self::LOCK_SECONDS);
    }

    public function clear(string $key): void
    {
        RateLimiter::clear($key);
    }

    /**
     * Checks the password against the account's hash, or against a dummy hash when there is no
     * usable account, so an unknown email takes as long to answer as a wrong password.
     */
    public function passwordMatches(?string $hash, string $password): bool
    {
        static $dummy = null;
        $dummy ??= Hash::make('dummy-password-for-timing');

        $matches = Hash::check($password, $hash ?? $dummy);

        return $hash !== null && $matches;
    }
}
