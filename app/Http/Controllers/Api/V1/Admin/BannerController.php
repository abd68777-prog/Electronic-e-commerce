<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Catalog\SortRequest;
use App\Http\Requests\Admin\Content\BannerRequest;
use App\Http\Resources\Admin\AdminBannerResource;
use App\Models\Banner;
use App\Services\ContentAdminService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

class BannerController extends Controller
{
    public function __construct(private readonly ContentAdminService $content) {}

    public function index(): AnonymousResourceCollection
    {
        return AdminBannerResource::collection($this->content->banners());
    }

    public function store(BannerRequest $request): JsonResponse
    {
        return AdminBannerResource::make($this->content->createBanner($request->validated()))->response()->setStatusCode(201);
    }

    public function update(BannerRequest $request, Banner $banner): AdminBannerResource
    {
        return AdminBannerResource::make($this->content->updateBanner($banner, $request->validated()));
    }

    public function destroy(Banner $banner): Response
    {
        $this->content->deleteBanner($banner);

        return response()->noContent();
    }

    public function sort(SortRequest $request): Response
    {
        $this->content->sortBanners($request->ids());

        return response()->noContent();
    }
}
