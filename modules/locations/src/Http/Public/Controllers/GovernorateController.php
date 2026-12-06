<?php

namespace Smartlife\Locations\Http\Public\Controllers;

use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Routing\Controller;
use Smartlife\Locations\Http\Public\Requests\ListGovernoratesRequest;
use Smartlife\Locations\Http\Public\Resources\GovernorateResource;
use Smartlife\Locations\Models\Governorate;

class GovernorateController extends Controller
{
    /**
     * Governorates in sort order: delivery-enabled only for checkout, all of them for signup.
     */
    public function index(ListGovernoratesRequest $request): AnonymousResourceCollection
    {
        $governorates = Governorate::query()
            ->when($request->isForDelivery(), fn ($query) => $query->deliveryEnabled())
            ->ordered()
            ->get();

        return GovernorateResource::collection($governorates);
    }
}
