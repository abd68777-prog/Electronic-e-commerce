<?php

namespace App\Providers;

use App\Auth\Abilities;
use App\Models\User;
use App\Services\SettingsService;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // One instance per request or queued job, so a setting is read from the cache once.
        $this->app->scoped(SettingsService::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        if (filled($proxies = config('smartlife.trusted_proxies'))) {
            TrustProxies::at($proxies === '*' ? '*' : array_map('trim', explode(',', $proxies)));
        }

        // Register, forgot-password and reset-password: 10 requests a minute per IP.
        RateLimiter::for('store-auth', fn (Request $request) => Limit::perMinute(10)->by($request->ip()));
        RateLimiter::for('admin-auth', fn (Request $request) => Limit::perMinute(10)->by($request->ip()));
        // Login, on top of the per-email lock (LoginThrottle): one address cannot try passwords across many accounts.
        RateLimiter::for('login', fn (Request $request) => Limit::perMinute(10)->by($request->route()?->getName().'|'.$request->ip()));
        RateLimiter::for('store-search', fn (Request $request) => Limit::perMinute(60)->by($request->route()?->getName().'|'.$request->ip()));
        RateLimiter::for('barcode-lookup', fn (Request $request) => Limit::perMinute(30)->by($request->ip()));
        RateLimiter::for('store-suggest', fn (Request $request) => Limit::perMinute(120)->by($request->ip()));
        RateLimiter::for('checkout-quote', fn (Request $request) => Limit::perMinute(30)->by('user:'.$request->user()?->id));
        RateLimiter::for('place-order', fn (Request $request) => Limit::perMinute(10)->by('user:'.$request->user()?->id));

        // One Gate per admin ability, used by admin routes as `can:<ability>`.
        foreach (Abilities::ALL as $ability) {
            Gate::define($ability, fn (User $user): bool => Abilities::has($user, $ability));
        }

        // Admin accounts reset in the panel; store accounts in the store (Next.js), in their language.
        ResetPassword::createUrlUsing(function (User $user, string $token): string {
            $query = http_build_query(['token' => $token, 'email' => $user->getEmailForPasswordReset()]);

            if ($user->isAdminUser()) {
                return config('smartlife.admin_url').'/reset-password?'.$query;
            }

            return config('smartlife.store_url').'/'.$user->preferredLocale().'/auth/reset?'.$query;
        });
    }
}
