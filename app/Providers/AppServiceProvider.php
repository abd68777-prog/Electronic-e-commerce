<?php

namespace App\Providers;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Register, forgot-password and reset-password: 10 requests a minute per IP.
        RateLimiter::for('store-auth', fn (Request $request) => Limit::perMinute(10)->by($request->ip()));

        // Reset links open the store (Next.js), in the user's language.
        ResetPassword::createUrlUsing(function (User $user, string $token): string {
            return config('smartlife.store_url').'/'.$user->preferredLocale().'/auth/reset?'.http_build_query([
                'token' => $token,
                'email' => $user->getEmailForPasswordReset(),
            ]);
        });
    }
}
