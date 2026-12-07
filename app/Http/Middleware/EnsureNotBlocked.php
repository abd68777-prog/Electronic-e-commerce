<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A blocked user loses every token on their next request and gets ACCOUNT_BLOCKED.
 */
class EnsureNotBlocked
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user?->isBlocked()) {
            $user->tokens()->delete();

            throw ApiException::make('ACCOUNT_BLOCKED', 403);
        }

        return $next($request);
    }
}
