<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Catalog\SortRequest;
use App\Http\Requests\Admin\Locations\DistrictIndexRequest;
use App\Http\Requests\Admin\Locations\DistrictRequest;
use App\Http\Requests\Admin\Locations\DistrictTextRequest;
use App\Http\Requests\Admin\Locations\GovernorateRequest;
use App\Http\Resources\Admin\AdminDistrictResource;
use App\Http\Resources\Admin\AdminGovernorateResource;
use App\Http\Resources\Admin\CustomDistrictResource;
use App\Services\LocationAdminService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Smartlife\Locations\Models\District;
use Smartlife\Locations\Models\Governorate;

/**
 * Governorates and districts in the panel (locations.manage).
 */
class LocationController extends Controller
{
    public function __construct(private readonly LocationAdminService $locations) {}

    public function governorates(): AnonymousResourceCollection
    {
        return AdminGovernorateResource::collection($this->locations->governorates());
    }

    public function updateGovernorate(GovernorateRequest $request, Governorate $governorate): AdminGovernorateResource
    {
        return AdminGovernorateResource::make($this->locations->updateGovernorate($governorate, $request->validated()));
    }

    public function districts(DistrictIndexRequest $request): AnonymousResourceCollection
    {
        return AdminDistrictResource::collection($this->locations->districts($request->governorateId()));
    }

    public function storeDistrict(DistrictRequest $request): JsonResponse
    {
        return AdminDistrictResource::make($this->locations->createDistrict($request->validated()))->response()->setStatusCode(201);
    }

    public function updateDistrict(DistrictRequest $request, District $district): AdminDistrictResource
    {
        return AdminDistrictResource::make($this->locations->updateDistrict($district, $request->validated()));
    }

    public function destroyDistrict(District $district): Response
    {
        $this->locations->deleteDistrict($district);

        return response()->noContent();
    }

    public function sortDistricts(SortRequest $request): Response
    {
        $this->locations->sortDistricts($request->ids());

        return response()->noContent();
    }

    /**
     * CustomDistrict rows, unpaginated.
     */
    public function customDistricts(DistrictIndexRequest $request): AnonymousResourceCollection
    {
        return CustomDistrictResource::collection($this->locations->customDistricts($request->governorateId(), $request->boolean('ignored')));
    }

    public function mergeDistrict(DistrictTextRequest $request, District $district): JsonResponse
    {
        $linked = $this->locations->mergeText($district, $request->validated('text'));

        return response()->json(['data' => ['district' => AdminDistrictResource::make($district)->resolve($request), 'linked_orders' => $linked]]);
    }

    public function ignoreCustomDistrict(DistrictTextRequest $request): Response
    {
        $this->locations->ignoreText((int) $request->validated('governorate_id'), $request->validated('text'));

        return response()->noContent();
    }

    public function restoreCustomDistrict(DistrictTextRequest $request): Response
    {
        $this->locations->restoreText((int) $request->validated('governorate_id'), $request->validated('text'));

        return response()->noContent();
    }
}
