<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Catalog\OptionValueRequest;
use App\Http\Requests\Admin\Catalog\SortRequest;
use App\Http\Resources\Admin\AdminOptionValueResource;
use App\Models\OptionType;
use App\Models\OptionValue;
use App\Services\Catalog\OptionCatalogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

class OptionValueController extends Controller
{
    public function __construct(private readonly OptionCatalogService $options) {}

    public function store(OptionValueRequest $request, OptionType $optionType): JsonResponse
    {
        return AdminOptionValueResource::make($this->options->createValue($optionType, $request->validated()))->response()->setStatusCode(201);
    }

    public function update(OptionValueRequest $request, OptionType $optionType, OptionValue $value): AdminOptionValueResource
    {
        return AdminOptionValueResource::make($this->options->updateValue($value, $request->validated()));
    }

    public function destroy(OptionType $optionType, OptionValue $value): Response
    {
        $this->options->deleteValue($value);

        return response()->noContent();
    }

    public function sort(SortRequest $request, OptionType $optionType): Response
    {
        $this->options->sortValues($optionType, $request->ids());

        return response()->noContent();
    }
}
