<?php

namespace App\Http\Resources\Admin;

use App\Models\OptionValue;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin OptionValue
 */
class AdminOptionValueResource extends JsonResource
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
            'label' => $this->label_ar,
            'label_en' => $this->label_en,
            'needs_fix' => $this->needsFix(),
            'color_hex' => $this->color_hex,
            'sort' => $this->sort,
            'is_hidden' => $this->is_hidden,
            'products_count' => (int) $this->products_count,
        ];
    }
}
