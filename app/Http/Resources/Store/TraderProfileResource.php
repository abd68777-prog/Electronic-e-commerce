<?php

namespace App\Http\Resources\Store;

use App\Models\TraderProfile;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Smartlife\Locations\Http\Public\Resources\DistrictResource;
use Smartlife\Locations\Http\Public\Resources\GovernorateResource;

/**
 * The trader's own view of their profile. The CR image path stays private: only has_cr_image.
 *
 * @mixin TraderProfile
 */
class TraderProfileResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'status' => $this->status->value,
            'source' => $this->source->value,
            'shop_name' => $this->shop_name,
            'governorate' => GovernorateResource::make($this->governorate)->resolve($request),
            'district' => $this->district ? DistrictResource::make($this->district)->resolve($request) : null,
            'district_other' => $this->district_other,
            'address' => $this->address,
            'has_cr_image' => $this->cr_image_path !== null,
            'last_reason' => $this->last_reason,
            'submitted_at' => $this->submitted_at?->toIso8601ZuluString(),
            'decided_at' => $this->decided_at?->toIso8601ZuluString(),
        ];
    }
}
