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
     * @return array{id: int, name: string, delivery_enabled: bool, center_lat: float|null, center_lng: float|null}
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->localizedName(),
            'delivery_enabled' => $this->delivery_enabled,
            'center_lat' => $this->center_lat === null ? null : (float) $this->center_lat,
            'center_lng' => $this->center_lng === null ? null : (float) $this->center_lng,
        ];
    }
}
