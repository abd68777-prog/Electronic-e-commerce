<?php

namespace App\Providers;

use App\Auth\Abilities;
use App\Models\User;
use App\Services\ExchangeRateService;
use App\Services\Media\CloudinaryClient;
use App\Services\Media\CloudinaryMediaStore;
use App\Services\Media\LocalMediaStore;
use App\Services\Media\MediaStore;
use App\Services\Monitoring\FailedJobAlerts;
use App\Services\Monitoring\ScheduleLog;
use App\Services\SettingsService;
use App\Services\Storefront\RevalidateBuffer;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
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
        $this->app->scoped(RevalidateBuffer::class);
        $this->app->scoped(ExchangeRateService::class);

        $this->app->singleton(CloudinaryClient::class, fn () => new CloudinaryClient(config('smartlife.media.cloudinary.url')));
        $this->app->singleton(MediaStore::class, fn ($app) => match (config('smartlife.media.driver')) {
            'cloudinary' => new CloudinaryMediaStore($app->make(CloudinaryClient::class), (string) config('smartlife.media.cloudinary.folder')),
            default => new LocalMediaStore,
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // The storefront tags a request, command or queued job touched go out once, when it ends.
        $this->app->terminating(fn () => $this->app->make(RevalidateBuffer::class)->flush());
        Queue::after(fn () => $this->app->make(RevalidateBuffer::class)->flush());
        Queue::exceptionOccurred(fn () => $this->app->make(RevalidateBuffer::class)->flush());

        // A job that failed for good: the developers' Telegram alert (MON2). Never disturbs the worker.
        Queue::failing(function (JobFailed $event): void {
            rescue(fn () => $this->app->make(FailedJobAlerts::class)->report($event));
        });

        // How each scheduled command ended, for the developers' metrics (MON1). Never stops the schedule.
        Event::listen([ScheduledTaskFinished::class, ScheduledTaskFailed::class], function (ScheduledTaskFinished|ScheduledTaskFailed $event): void {
            rescue(fn () => $this->app->make(ScheduleLog::class)->record($event));
        });

        if (filled($proxies = config('smartlife.trusted_proxies'))) {
            TrustProxies::at($proxies === '*' ? '*' : array_map('trim', explode(',', $proxies)));
        }

        // Register, forgot-password and reset-password: 10 requests a minute per IP.
        RateLimiter::for('store-auth', fn (Request $request) => Limit::perMinute(10)->by($request->ip()));
        RateLimiter::for('admin-auth', fn (Request $request) => Limit::perMinute(10)->by($request->ip()));
        // Login, on top of the per-email lock (LoginThrottle): one address cannot try passwords across many accounts.
        RateLimiter::for('login', fn (Request $request) => Limit::perMinute(10)->by($request->route()?->getName().'|'.$request->ip()));
        RateLimiter::for('store-search', fn (Request $request) => Limit::perMinute(60)->by($request->route()?->getName().'|'.$request->ip()));
        // Search results and facets: the storefront server, known by its key, has one allowance of its own
        // for all its visitors (REQ20). A wrong or missing key is a normal visitor, never an error.
        RateLimiter::for('storefront-search', fn (Request $request) => self::isStorefrontServer($request)
            ? Limit::perMinute((int) config('smartlife.storefront.search_per_minute'))->by($request->route()?->getName().'|storefront')
            : Limit::perMinute(60)->by($request->route()?->getName().'|'.$request->ip()));
        RateLimiter::for('barcode-lookup', fn (Request $request) => Limit::perMinute(30)->by($request->ip()));
        RateLimiter::for('store-suggest', fn (Request $request) => Limit::perMinute(120)->by($request->ip()));
        RateLimiter::for('checkout-quote', fn (Request $request) => Limit::perMinute(30)->by('user:'.$request->user()?->id));
        RateLimiter::for('place-order', fn (Request $request) => Limit::perMinute(10)->by('user:'.$request->user()?->id));

        // One Gate per admin ability, used by admin routes as `can:<ability>`.
        foreach (Abilities::ALL as $ability) {
            Gate::define($ability, fn (User $user): bool => Abilities::has($user, $ability));
        }
    }

    /**
     * Whether the request carries the storefront's key, compared in constant time. No key set: nobody does.
     */
    private static function isStorefrontServer(Request $request): bool
    {
        $key = (string) config('smartlife.storefront.key');

        return $key !== '' && hash_equals($key, (string) $request->header('X-Storefront-Key'));
    }
}
