<?php

namespace App\Http\Resources\Admin;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Smartlife\Locations\Models\Governorate;

/**
 * AdminGovernorate. Expects districts_count.
 *
 * @mixin Governorate
 */
class AdminGovernorateResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name_ar' => $this->name_ar,
            'name_en' => $this->name_en,
            'sort' => $this->sort,
            'delivery_enabled' => $this->delivery_enabled,
            'delivery_fee' => $this->delivery_fee,
            'delivery_days_min' => $this->delivery_days_min,
            'delivery_days_max' => $this->delivery_days_max,
            'center_lat' => $this->center_lat === null ? null : (float) $this->center_lat,
            'center_lng' => $this->center_lng === null ? null : (float) $this->center_lng,
            'districts_count' => (int) $this->districts_count,
        ];
    }
}
