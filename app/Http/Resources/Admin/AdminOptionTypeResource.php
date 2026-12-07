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
            'display' => $this->display->value,
            'sort' => $this->sort,
            'values' => AdminOptionValueResource::collection($this->whenLoaded('values')),
        ];
    }
}
