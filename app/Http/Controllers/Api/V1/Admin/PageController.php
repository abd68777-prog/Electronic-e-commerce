<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\PageKey;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Content\PageRequest;
use App\Http\Resources\Admin\AdminPageResource;
use App\Services\ContentAdminService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * The static pages. {key} is limited to PageKey by the route.
 */
class PageController extends Controller
{
    public function __construct(private readonly ContentAdminService $content) {}

    public function index(): AnonymousResourceCollection
    {
        return AdminPageResource::collection($this->content->pages());
    }

    public function show(string $key): AdminPageResource
    {
        return AdminPageResource::make($this->content->page(PageKey::from($key)));
    }

    /**
     * 200 even when the page is stored for the first time (a resource would answer 201).
     */
    public function update(PageRequest $request, string $key): JsonResponse
    {
        return AdminPageResource::make($this->content->savePage(PageKey::from($key), $request->validated(), $request->user()))
            ->response()
            ->setStatusCode(200);
    }
}
