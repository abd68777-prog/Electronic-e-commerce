<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sets the app locale from Accept-Language (ar|en). Arabic is the default.
 */
class SetLocale
{
    public const SUPPORTED = ['ar', 'en'];

    public const DEFAULT = 'ar';

    public function handle(Request $request, Closure $next): Response
    {
        app()->setLocale(self::resolve($request));

        return $next($request);
    }

    public static function resolve(Request $request): string
    {
        if (trim((string) $request->header('Accept-Language', '')) === '') {
            return self::DEFAULT;
        }

        // Falls back to the first supported entry (ar) when nothing matches.
        return $request->getPreferredLanguage(self::SUPPORTED) ?? self::DEFAULT;
    }
}
