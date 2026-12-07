<?php

namespace App\Services\Html;

use HTMLPurifier_AttrTransform;
use HTMLPurifier_Config;
use HTMLPurifier_Context;

/**
 * HTML Purifier transform: an image from anywhere but the site's public storage loses its src,
 * and an img without src is then removed.
 */
class EditorImageSource extends HTMLPurifier_AttrTransform
{
    public function __construct(private readonly string $storagePrefix) {}

    /**
     * @param  array<string, string>  $attr
     * @param  HTMLPurifier_Config  $config
     * @param  HTMLPurifier_Context  $context
     * @return array<string, string>
     */
    public function transform($attr, $config, $context)
    {
        if (! isset($attr['src']) || ! str_starts_with($attr['src'], $this->storagePrefix) || str_contains($attr['src'], '..')) {
            unset($attr['src']);
        }

        return $attr;
    }
}
