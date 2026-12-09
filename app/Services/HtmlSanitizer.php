<?php

namespace App\Services;

use App\Services\Html\EditorImageSource;
use App\Services\Html\ExternalLinkRel;
use App\Services\Media\MediaStore;
use HTMLPurifier_Config;
use Mews\Purifier\Purifier;

/**
 * Cleans rich-text HTML from the admin editor (product descriptions, static pages) with HTML
 * Purifier and the `editor` profile of config/purifier.php. Only the editor's tags survive; links are http, https, mailto or tel, external ones
 * get rel="noopener nofollow"; images must come from the media store (MediaStore::urlPrefix). Scripts, styles,
 * event attributes and iframes are always removed.
 */
class HtmlSanitizer
{
    public function __construct(
        private readonly Purifier $purifier,
        private readonly MediaStore $store,
    ) {}

    public function clean(?string $html): ?string
    {
        if ($html === null) {
            return null;
        }

        $internalHosts = $this->internalHosts();
        $storagePrefix = $this->store->urlPrefix();

        $clean = trim($this->purifier->clean($html, config('purifier.settings.editor'), function (HTMLPurifier_Config $config) use ($internalHosts, $storagePrefix): void {
            $definition = $config->maybeGetRawHTMLDefinition();

            if ($definition !== null) {
                $definition->addBlankElement('a')->attr_transform_post[] = new ExternalLinkRel($internalHosts);
                $definition->addBlankElement('img')->attr_transform_post[] = new EditorImageSource($storagePrefix);
            }
        }));

        return $clean === '' ? null : $clean;
    }

    /**
     * Hosts whose links are not external: the store and the API (public storage).
     *
     * @return list<string>
     */
    private function internalHosts(): array
    {
        $urls = [config('smartlife.store_url'), config('app.url')];

        return array_values(array_unique(array_filter(array_map(
            fn (?string $url) => $url === null ? null : strtolower((string) parse_url($url, PHP_URL_HOST)),
            $urls,
        ))));
    }
}
