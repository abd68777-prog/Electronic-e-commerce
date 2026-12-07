<?php

/**
 * HTML Purifier (mews/purifier). Used only through App\Services\HtmlSanitizer, which adds the
 * runtime rules (external link rel, images from public storage only).
 *
 * @link http://htmlpurifier.org/live/configdoc/plain.html
 */
return [
    'encoding' => 'UTF-8',
    'finalize' => true,
    'ignoreNonStrings' => false,
    'cachePath' => storage_path('app/purifier'),
    'cacheFileMode' => 0755,
    'settings' => [
        // Rich text from the admin editor: product descriptions and static pages.
        'editor' => [
            'HTML.Doctype' => 'XHTML 1.0 Transitional',
            'HTML.Allowed' => 'p,br,strong,em,u,s,h2,h3,h4,ul,ol,li,a[href|target|rel],img[src|alt|width|height],'
                .'blockquote,table,thead,tbody,tr,th,td,hr,span[style]',
            'CSS.AllowedProperties' => 'color,text-align',
            'URI.AllowedSchemes' => ['http' => true, 'https' => true, 'mailto' => true, 'tel' => true],
            'Attr.AllowedFrameTargets' => ['_blank'],
            'Attr.AllowedRel' => ['noopener', 'nofollow', 'noreferrer'],
            'AutoFormat.AutoParagraph' => false,
            'AutoFormat.RemoveEmpty' => false,
            'HTML.DefinitionID' => 'smartlife-editor',
            'HTML.DefinitionRev' => 1,
            // HtmlSanitizer adds transforms holding runtime values (hosts), so never cache.
            'Cache.DefinitionImpl' => null,
        ],
    ],
];
