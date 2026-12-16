<?php

namespace App\Http\Controllers\Api\V1\Store;

use App\Http\Controllers\Controller;
use App\Http\Resources\Store\PublicSettingsResource;
use App\Http\Resources\Store\SitemapResource;
use App\Http\Resources\Store\StaticPageResource;
use App\Services\Storefront\ContentService;

/**
 * Public content: static pages, public store settings and the sitemap.
 */
class ContentController extends Controller
{
    public function __construct(private readonly ContentService $content) {}

    public function page(string $key): StaticPageResource
    {
        return StaticPageResource::make($this->content->publicPage($key));
    }

    public function settings(): PublicSettingsResource
    {
        return PublicSettingsResource::make($this->content->publicSettings());
    }

    public function sitemap(): SitemapResource
    {
        return SitemapResource::make($this->content->sitemap());
    }
}
