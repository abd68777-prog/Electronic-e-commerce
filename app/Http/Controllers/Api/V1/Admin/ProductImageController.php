<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Catalog\ProductImagesUploadRequest;
use App\Http\Requests\Admin\Catalog\ProductImageUpdateRequest;
use App\Http\Requests\Admin\Catalog\SortRequest;
use App\Http\Resources\Admin\AdminProductImageResource;
use App\Models\Product;
use App\Models\ProductImage;
use App\Services\Catalog\ProductImageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

class ProductImageController extends Controller
{
    public function __construct(private readonly ProductImageService $images) {}

    public function store(ProductImagesUploadRequest $request, Product $product): JsonResponse
    {
        $images = $this->images->upload($product, $request->images(), $request->optionValueIds());

        return AdminProductImageResource::collection($images)->response()->setStatusCode(201);
    }

    public function sort(SortRequest $request, Product $product): Response
    {
        $this->images->sort($product, $request->ids());

        return response()->noContent();
    }

    public function update(ProductImageUpdateRequest $request, Product $product, ProductImage $image): AdminProductImageResource
    {
        return AdminProductImageResource::make($this->images->setOptionValues($image, $request->optionValueIds()));
    }

    public function destroy(Product $product, ProductImage $image): Response
    {
        $this->images->delete($image);

        return response()->noContent();
    }
}
