<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A disabled staff member loses every token on their next request and gets ACCOUNT_BLOCKED (T25).
 */
class EnsureStaffActive
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user?->isDisabled()) {
            $user->tokens()->delete();

            throw ApiException::make('ACCOUNT_BLOCKED', 403);
        }

        return $next($request);
    }
}
