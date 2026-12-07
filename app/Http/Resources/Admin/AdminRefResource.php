<?php

namespace App\Http\Resources\Admin;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * AdminRef: {id, name_ar, name_en} of a category, brand…
 *
 * @mixin Model
 */
class AdminRefResource extends JsonResource
{
    /**
     * @return array{id: int, name_ar: string, name_en: string|null}
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name_ar' => $this->name_ar,
            'name_en' => $this->name_en,
        ];
    }
}
