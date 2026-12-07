<?php

namespace App\Services;

/**
 * Cleans rich-text HTML from the admin editor (product descriptions, static pages).
 *
 * TODO(T12): replace with HTML Purifier and the allow-list of T12. Until then every tag is
 * stripped, so nothing unsafe can be stored.
 */
class HtmlSanitizer
{
    public function clean(?string $html): ?string
    {
        if ($html === null) {
            return null;
        }

        $text = trim(strip_tags($html));

        return $text === '' ? null : $text;
    }
}
