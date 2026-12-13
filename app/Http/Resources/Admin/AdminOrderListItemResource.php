<?php

namespace App\Http\Resources\Admin;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Services\ExchangeRateService;
use App\Services\Orders\AdminOrderService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * AdminOrderListItem. available_actions and advance_to as in AdminOrderDetail, for the viewer;
 * load it from AdminOrderService::listQuery so they cost no query per row.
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
        $service = app(AdminOrderService::class);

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
            'available_actions' => $service->availableActions($this->resource, $request->user()),
            'advance_to' => array_map(fn (OrderStatus $status) => $status->value, $service->advanceTo($this->resource)),
        ];
    }
}
