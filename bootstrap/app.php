<?php

use App\Exceptions\ApiException;
use App\Http\Middleware\EnsureAdminUser;
use App\Http\Middleware\EnsureNotBlocked;
use App\Http\Middleware\EnsureStaffActive;
use App\Http\Middleware\EnsureStoreUser;
use App\Http\Middleware\OptionalStoreAuth;
use App\Http\Middleware\SetLocale;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        apiPrefix: 'api/v1',
        then: function () {
            Route::middleware('api')
                ->prefix('api/v1/admin')
                ->name('admin.')
                ->group(base_path('routes/admin.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Global, so the locale is also set for 404s on unknown routes.
        $middleware->append(SetLocale::class);

        $middleware->alias([
            'abilities' => CheckAbilities::class,
            'ability' => CheckForAnyAbility::class,
            'store.optional' => OptionalStoreAuth::class,
        ]);

        // Protected store routes: a store token of a customer or trader who is not blocked.
        $middleware->group('store.auth', [
            'auth:sanctum',
            CheckAbilities::class.':store',
            EnsureStoreUser::class,
            EnsureNotBlocked::class,
        ]);

        // Protected admin routes: an admin token of the owner or an active staff member.
        $middleware->group('admin.auth', [
            'auth:sanctum',
            CheckAbilities::class.':admin',
            EnsureAdminUser::class,
            EnsureStaffActive::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $isApi = fn (Request $request) => $request->is('api/*') || $request->expectsJson();

        $exceptions->shouldRenderJsonWhen($isApi);

        // A business error below 500 (409 STATE_CONFLICT, 422 COUPON_INVALID, ...) is an expected
        // answer, not a fault: it is not logged. So the logs hold real errors only, and a log that
        // cannot be written never turns a documented 4xx into a 500.
        $exceptions->dontReportWhen(fn (Throwable $e) => $e instanceof ApiException && $e->httpStatus < 500);

        // Unified error shape {code, message, details}. ApiException renders itself.
        $exceptions->render(function (ValidationException $e, Request $request) use ($isApi) {
            if ($isApi($request)) {
                return ApiException::respond('VALIDATION_FAILED', 422, $e->errors());
            }
        });

        $exceptions->render(function (AuthenticationException $e, Request $request) use ($isApi) {
            if ($isApi($request)) {
                return ApiException::respond('UNAUTHENTICATED', 401);
            }
        });

        // Safety net: a delete that MySQL refuses because another row still points to it (1451,
        // ON DELETE RESTRICT) is 409 IN_USE, not 500. Each Service checks its own references first;
        // reaching this means one was missed, so it is still logged.
        $exceptions->render(function (QueryException $e, Request $request) use ($isApi) {
            if ($isApi($request) && ($e->errorInfo[1] ?? null) === 1451) {
                return ApiException::respond('IN_USE', 409);
            }
        });

        // ModelNotFound → 404 and AuthorizationException → 403 arrive here already
        // converted to HTTP exceptions, as do ThrottleRequestsException (429).
        $exceptions->render(function (HttpExceptionInterface $e, Request $request) use ($isApi) {
            if (! $isApi($request)) {
                return null;
            }

            $status = $e->getStatusCode();
            $code = match ($status) {
                401 => 'UNAUTHENTICATED',
                403 => 'FORBIDDEN',
                404 => 'NOT_FOUND',
                405 => 'METHOD_NOT_ALLOWED',
                429 => 'TOO_MANY_REQUESTS',
                default => $status >= 500 ? 'SERVER_ERROR' : 'BAD_REQUEST',
            };

            $details = [];
            if ($status === 429 && isset($e->getHeaders()['Retry-After'])) {
                $details['retry_after'] = (int) $e->getHeaders()['Retry-After'];
            }

            return ApiException::respond($code, $status, $details)->withHeaders($e->getHeaders());
        });

        $exceptions->render(function (Throwable $e, Request $request) use ($isApi) {
            if ($isApi($request) && ! config('app.debug')) {
                return ApiException::respond('SERVER_ERROR', 500);
            }
        });
    })->create();
