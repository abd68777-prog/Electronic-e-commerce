<?php

namespace Smartlife\Locations\Http\Public\Controllers;

use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Routing\Controller;
use Smartlife\Locations\Http\Public\Resources\DistrictResource;
use Smartlife\Locations\Models\Governorate;

class DistrictController extends Controller
{
    /**
     * Visible districts of a governorate in sort order. An unknown governorate returns 404.
     */
    public function index(Governorate $governorate): AnonymousResourceCollection
    {
        return DistrictResource::collection(
            $governorate->districts()->visible()->ordered()->get()
        );
    }
}
