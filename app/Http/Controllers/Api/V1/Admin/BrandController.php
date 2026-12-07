<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Catalog\BrandRequest;
use App\Http\Requests\Admin\Catalog\SortRequest;
use App\Http\Resources\Admin\AdminBrandResource;
use App\Models\Brand;
use App\Services\Catalog\BrandService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

class BrandController extends Controller
{
    public function __construct(private readonly BrandService $brands) {}

    public function index(): AnonymousResourceCollection
    {
        return AdminBrandResource::collection($this->brands->list());
    }

    public function store(BrandRequest $request): JsonResponse
    {
        return AdminBrandResource::make($this->brands->create($request->validated()))->response()->setStatusCode(201);
    }

    public function show(Brand $brand): AdminBrandResource
    {
        return AdminBrandResource::make($this->brands->present($brand));
    }

    public function update(BrandRequest $request, Brand $brand): AdminBrandResource
    {
        return AdminBrandResource::make($this->brands->update($brand, $request->validated()));
    }

    public function destroy(Brand $brand): Response
    {
        $this->brands->delete($brand);

        return response()->noContent();
    }

    public function sort(SortRequest $request): Response
    {
        $this->brands->sort($request->ids());

        return response()->noContent();
    }
}
