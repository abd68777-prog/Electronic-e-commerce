<?php

namespace App\Http\Resources\Admin;

use App\Models\OptionType;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin OptionType
 */
class AdminOptionTypeResource extends JsonResource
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
            'unit' => $this->unit,
            'unit_en' => $this->unit_en,
            'unit_spaced' => $this->unit_spaced,
            'display' => $this->display->value,
            'has_images' => $this->has_images,
            'sort' => $this->sort,
            'products_count' => (int) $this->products_count,
            'values' => AdminOptionValueResource::collection($this->whenLoaded('values')),
        ];
    }
}
