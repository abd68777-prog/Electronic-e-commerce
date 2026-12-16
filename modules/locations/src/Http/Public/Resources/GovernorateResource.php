<?php

namespace Smartlife\Locations\Http\Public\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Smartlife\Locations\Models\Governorate;

/**
 * @mixin Governorate
 */
class GovernorateResource extends JsonResource
{
    /**
     * @return array{id: int, name: string, delivery_enabled: bool, delivery_fee: string|null, delivery_days_min: int|null, delivery_days_max: int|null, center_lat: float|null, center_lng: float|null}
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->localizedName(),
            'delivery_enabled' => $this->delivery_enabled,
            'delivery_fee' => $this->delivery_fee,
            'delivery_days_min' => $this->delivery_days_min,
            'delivery_days_max' => $this->delivery_days_max,
            'center_lat' => $this->center_lat === null ? null : (float) $this->center_lat,
            'center_lng' => $this->center_lng === null ? null : (float) $this->center_lng,
        ];
    }
}
