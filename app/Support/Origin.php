<?php

namespace App\Support;

/**
 * The origin (scheme://host[:port]) of a URL, for CORS: a browser's Origin header never has a path,
 * so ADMIN_URL=https://site/admin is allowed as https://site.
 */
final class Origin
{
    /**
     * A value without a scheme and host is returned trimmed, as written.
     */
    public static function fromUrl(string $url): string
    {
        $url = trim($url);
        $parts = parse_url($url);

        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return rtrim($url, '/');
        }

        $port = isset($parts['port']) ? ':'.$parts['port'] : '';

        return strtolower($parts['scheme']).'://'.strtolower($parts['host']).$port;
    }
}
