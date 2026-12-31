<?php

namespace App\Http\Controllers\Api\V1\Store;

use App\Http\Controllers\Controller;
use App\Http\Requests\Store\ProductRequests\CreateProductRequest;
use App\Http\Resources\Store\ProductRequestResource;
use App\Services\ProductRequestService;
use Illuminate\Http\JsonResponse;

class ProductRequestController extends Controller
{
    public function store(CreateProductRequest $request, ProductRequestService $productRequests): JsonResponse
    {
        $productRequest = $productRequests->create($request->user(), $request->safe()->only(['description', 'phone']), $request->file('image'));

        return ProductRequestResource::make($productRequest)->response()->setStatusCode(201);
    }
}
