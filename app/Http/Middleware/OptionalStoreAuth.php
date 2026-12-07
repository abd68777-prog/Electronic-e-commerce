<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * For public store routes (catalog, product pages): a valid store token of a customer or trader
 * who is not blocked sets the user, so prices follow their tier; anything else continues as a
 * guest without an error.
 */
class OptionalStoreAuth
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->bearerToken() !== null) {
            $user = Auth::guard('sanctum')->user();

            if ($user !== null && $user->tokenCan('store') && $user->isStoreUser() && ! $user->isBlocked()) {
                Auth::setUser($user);
                $request->setUserResolver(fn () => $user);
            }
        }

        return $next($request);
    }
}
