<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The developers' dashboard, known by its key in X-Monitor-Key (MONITOR_KEY). No key set: nobody gets in.
 */
class EnsureMonitorKey
{
    /**
     * @param  Closure(Request): Response  $next
     *
     * @throws AuthenticationException
     */
    public function handle(Request $request, Closure $next): Response
    {
        $key = (string) config('smartlife.monitor.key');

        if ($key === '' || ! hash_equals($key, (string) $request->header('X-Monitor-Key'))) {
            throw new AuthenticationException;
        }

        return $next($request);
    }
}
