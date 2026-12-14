<?php

namespace App\Http\Resources\Admin;

use App\Http\Resources\Concerns\LocalizedName;
use App\Models\TraderProfile;
use App\Services\CustomerService;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * AdminTraderListItem; id is the user's id. orders_count and wholesale_total come with the list
 * query (CustomerService::tradersQuery); the detail, loaded alone, counts them here.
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
        $loaded = $this->resource->getAttributes();
        $decider = $this->decided_at === null ? null : $this->decidedBy;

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
            // Who made the decision shown in decided_at (null when there is no decision date).
            'decided_by' => $decider === null ? null : ['id' => $decider->id, 'name' => $decider->name],
            'orders_count' => array_key_exists('orders_count', $loaded)
                ? (int) $loaded['orders_count']
                : $this->user->orders()->count(),
            'wholesale_total' => array_key_exists('wholesale_total', $loaded)
                ? Money::format((string) ($loaded['wholesale_total'] ?? '0'))
                : app(CustomerService::class)->traderWholesaleTotal($this->resource),
        ];
    }
}
