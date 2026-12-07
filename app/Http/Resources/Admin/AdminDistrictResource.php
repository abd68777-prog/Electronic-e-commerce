<?php

namespace App\Http\Resources\Admin;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Smartlife\Locations\Models\District;

/**
 * AdminDistrict.
 *
 * @mixin District
 */
class AdminDistrictResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'governorate_id' => $this->governorate_id,
            'name_ar' => $this->name_ar,
            'name_en' => $this->name_en,
            'is_visible' => $this->is_visible,
            'sort' => $this->sort,
        ];
    }
}
