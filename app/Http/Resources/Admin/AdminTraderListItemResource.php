<?php

namespace App\Http\Resources\Admin;

use App\Http\Resources\Concerns\LocalizedName;
use App\Models\TraderProfile;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * AdminTraderListItem; id is the user's id.
 *
 * @mixin TraderProfile
 */
class AdminTraderListItemResource extends JsonResource
{
    use LocalizedName;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->user->id,
            'name' => $this->user->name,
            'email' => $this->user->email,
            'phone' => $this->user->phone,
            'shop_name' => $this->shop_name,
            'governorate_name' => $this->localized($this->governorate->name_ar, $this->governorate->name_en),
            'status' => $this->status->value,
            'source' => $this->source->value,
            'submitted_at' => $this->submitted_at?->toIso8601ZuluString(),
            'decided_at' => $this->decided_at?->toIso8601ZuluString(),
        ];
    }
}
