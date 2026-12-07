<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Admin routes are for the owner and staff only; a customer or trader gets FORBIDDEN.
 */
class EnsureAdminUser
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user()?->isAdminUser()) {
            throw ApiException::make('FORBIDDEN', 403);
        }

        return $next($request);
    }
}
