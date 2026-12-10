<?php

namespace App\Http\Resources\Store;

use App\Models\Order;
use App\Services\ExchangeRateService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * OrderSummary, a row of "my orders". item_count is the number of pieces (items_sum_qty).
 *
 * @mixin Order
 */
class OrderSummaryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'number' => $this->number,
            'submitted_at' => $this->submitted_at->toIso8601ZuluString(),
            'total' => $this->total,
            'total_syp' => app(ExchangeRateService::class)->toSypAt($this->total, $this->exchange_rate),
            'status' => $this->status->value,
            'payment_method' => $this->payment_method->value,
            'item_count' => (int) ($this->items_sum_qty ?? 0),
        ];
    }
}
