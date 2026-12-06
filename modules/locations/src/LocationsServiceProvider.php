<?php

namespace Smartlife\Locations;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * Registers the locations module: config, migrations and the public routes.
 */
class LocationsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/locations.php', 'locations');
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        Route::middleware(config('locations.route_middleware'))
            ->prefix(config('locations.route_prefix'))
            ->name('locations.')
            ->group(__DIR__.'/../routes/public.php');

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/locations.php' => config_path('locations.php'),
            ], 'locations-config');
        }
    }
}
