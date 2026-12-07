<?php

namespace App\Http\Resources\Store;

use App\Enums\PriceType;
use App\Models\User;
use App\Services\PricingService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin User
 */
class StoreUserResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $profile = $this->traderProfile;

        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'phone' => $this->phone,
            'type' => $this->type->value,
            'locale' => $this->locale,
            'trader_status' => $profile?->status->value,
            'pricing_tier' => (app(PricingService::class)->isApprovedTrader($this->resource) ? PriceType::Wholesale : PriceType::Retail)->value,
            'can_checkout' => $this->resource->canCheckout(),
            'created_at' => $this->created_at?->toIso8601ZuluString(),
        ];
    }
}
