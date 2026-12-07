<?php

namespace App\Http\Resources\Store;

use App\Models\Address;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Smartlife\Locations\Http\Public\Resources\DistrictResource;
use Smartlife\Locations\Http\Public\Resources\GovernorateResource;

/**
 * @mixin Address
 */
class AddressResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'label' => $this->label,
            'governorate' => GovernorateResource::make($this->governorate)->resolve($request),
            'district' => $this->district ? DistrictResource::make($this->district)->resolve($request) : null,
            'district_other' => $this->district_other,
            'address_line' => $this->address_line,
            'lat' => (float) $this->lat,
            'lng' => (float) $this->lng,
            'is_default' => $this->is_default,
        ];
    }
}
