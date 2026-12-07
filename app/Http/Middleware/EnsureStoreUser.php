<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Store routes are for customers and traders only; an owner or staff account gets FORBIDDEN.
 */
class EnsureStoreUser
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user()?->isStoreUser()) {
            throw ApiException::make('FORBIDDEN', 403);
        }

        return $next($request);
    }
}
