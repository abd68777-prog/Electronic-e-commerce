<?php

namespace App\Http\Resources\Admin;

use App\Models\Order;
use App\Services\ExchangeRateService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * AdminOrderListItem.
 *
 * @mixin Order
 */
class AdminOrderListItemResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'number' => $this->number,
            'submitted_at' => $this->submitted_at->toIso8601ZuluString(),
            'customer_name' => $this->customer_name,
            'customer_phone' => $this->customer_phone,
            'governorate_name' => $this->governorate_name,
            'type' => $this->type->value,
            'payment_method' => $this->payment_method->value,
            'total' => $this->total,
            'total_syp' => app(ExchangeRateService::class)->toSypAt($this->total, $this->exchange_rate),
            'status' => $this->status->value,
        ];
    }
}
