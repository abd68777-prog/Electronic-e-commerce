<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Catalog\OptionTypeRequest;
use App\Http\Requests\Admin\Catalog\SortRequest;
use App\Http\Resources\Admin\AdminOptionTypeResource;
use App\Models\OptionType;
use App\Services\Catalog\OptionCatalogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

class OptionTypeController extends Controller
{
    public function __construct(private readonly OptionCatalogService $options) {}

    public function index(): AnonymousResourceCollection
    {
        return AdminOptionTypeResource::collection($this->options->list());
    }

    public function store(OptionTypeRequest $request): JsonResponse
    {
        return AdminOptionTypeResource::make($this->options->createType($request->validated()))->response()->setStatusCode(201);
    }

    public function update(OptionTypeRequest $request, OptionType $optionType): AdminOptionTypeResource
    {
        return AdminOptionTypeResource::make($this->options->updateType($optionType, $request->validated()));
    }

    public function destroy(OptionType $optionType): Response
    {
        $this->options->deleteType($optionType);

        return response()->noContent();
    }

    public function sort(SortRequest $request): Response
    {
        $this->options->sortTypes($request->ids());

        return response()->noContent();
    }
}
