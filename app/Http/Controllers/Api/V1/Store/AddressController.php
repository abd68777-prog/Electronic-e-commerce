<?php

namespace App\Http\Controllers\Api\V1\Store;

use App\Http\Controllers\Controller;
use App\Http\Requests\Store\Account\AddressRequest;
use App\Http\Resources\Store\AddressResource;
use App\Services\AddressService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

class AddressController extends Controller
{
    public function __construct(private readonly AddressService $addresses) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        return AddressResource::collection($this->addresses->listFor($request->user()));
    }

    public function store(AddressRequest $request): JsonResponse
    {
        $address = $this->addresses->create($request->user(), $request->validated());

        return AddressResource::make($address)->response()->setStatusCode(201);
    }

    public function show(Request $request, int $address): AddressResource
    {
        return AddressResource::make($this->addresses->findFor($request->user(), $address));
    }

    public function update(AddressRequest $request, int $address): AddressResource
    {
        $model = $this->addresses->findFor($request->user(), $address);

        return AddressResource::make($this->addresses->update($model, $request->validated()));
    }

    public function destroy(Request $request, int $address): Response
    {
        $this->addresses->delete($this->addresses->findFor($request->user(), $address));

        return response()->noContent();
    }
}
