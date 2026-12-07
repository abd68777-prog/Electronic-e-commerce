<?php

namespace App\Http\Resources\Admin;

use App\Models\User;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * AdminCustomerListItem. Expects orders_count and confirmed_total (CustomerService).
 *
 * @mixin User
 */
class AdminCustomerListItemResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'phone' => $this->phone,
            'type' => $this->type->value,
            'trader_status' => $this->traderProfile?->status->value,
            'status' => $this->status->value,
            'orders_count' => (int) $this->orders_count,
            'confirmed_total' => Money::format((string) ($this->confirmed_total ?? '0')),
            'created_at' => $this->created_at->toIso8601ZuluString(),
        ];
    }
}
