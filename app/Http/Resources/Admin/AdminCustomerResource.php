<?php

namespace App\Http\Resources\Admin;

use App\Auth\Abilities;
use App\Http\Resources\Store\AddressResource;
use App\Http\Resources\Store\TraderProfileResource;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * AdminCustomerDetail. blocked_reason only for viewers with customers.block.
 *
 * @mixin User
 */
class AdminCustomerResource extends AdminCustomerListItemResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $this->resource->loadMissing(['addresses.governorate', 'addresses.district', 'traderProfile.governorate', 'traderProfile.district', 'blockedBy']);

        return [
            ...parent::toArray($request),
            'locale' => $this->locale,
            'last_login_at' => $this->last_login_at?->toIso8601ZuluString(),
            'addresses' => AddressResource::collection($this->addresses)->resolve($request),
            'trader' => $this->traderProfile ? TraderProfileResource::make($this->traderProfile)->resolve($request) : null,
            'blocked_reason' => $request->user()?->can(Abilities::CUSTOMERS_BLOCK) ? $this->blocked_reason : null,
            'blocked_by' => $this->blockedBy ? ['id' => $this->blockedBy->id, 'name' => $this->blockedBy->name] : null,
            'blocked_at' => $this->blocked_at?->toIso8601ZuluString(),
        ];
    }
}
