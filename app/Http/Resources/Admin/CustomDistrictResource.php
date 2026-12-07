<?php

namespace App\Http\Resources\Admin;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * CustomDistrict: a free-text district customers typed, from LocationAdminService::customDistricts().
 *
 * @property array{governorate_id: int, governorate_name: string, text: string, count: int} $resource
 */
class CustomDistrictResource extends JsonResource
{
    /**
     * @return array{governorate_id: int, governorate_name: string, text: string, count: int}
     */
    public function toArray(Request $request): array
    {
        return [
            'governorate_id' => $this->resource['governorate_id'],
            'governorate_name' => $this->resource['governorate_name'],
            'text' => $this->resource['text'],
            'count' => $this->resource['count'],
        ];
    }
}
