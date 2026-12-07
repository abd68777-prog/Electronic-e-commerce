<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Catalog\VariantAvailabilityRequest;
use App\Http\Resources\Admin\AdminVariantResource;
use App\Models\Variant;
use App\Services\Catalog\VariantService;

class VariantController extends Controller
{
    public function __construct(private readonly VariantService $variants) {}

    public function availability(VariantAvailabilityRequest $request, Variant $variant): AdminVariantResource
    {
        $variant = $this->variants->setAvailability($variant, $request->boolean('is_available'));
        $variant->load(['values', 'product.category', 'product.optionTypes']);

        return AdminVariantResource::make($variant);
    }
}
