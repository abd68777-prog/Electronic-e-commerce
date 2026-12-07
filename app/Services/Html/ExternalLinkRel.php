<?php

namespace App\Services\Html;

use HTMLPurifier_AttrTransform;
use HTMLPurifier_Config;
use HTMLPurifier_Context;

/**
 * HTML Purifier transform: a link to another site gets rel="noopener nofollow".
 */
class ExternalLinkRel extends HTMLPurifier_AttrTransform
{
    /**
     * @param  list<string>  $internalHosts
     */
    public function __construct(private readonly array $internalHosts) {}

    /**
     * @param  array<string, string>  $attr
     * @param  HTMLPurifier_Config  $config
     * @param  HTMLPurifier_Context  $context
     * @return array<string, string>
     */
    public function transform($attr, $config, $context)
    {
        $host = isset($attr['href']) ? parse_url($attr['href'], PHP_URL_HOST) : null;

        if (is_string($host) && ! in_array(strtolower($host), $this->internalHosts, true)) {
            $attr['rel'] = 'noopener nofollow';
        }

        return $attr;
    }
}
