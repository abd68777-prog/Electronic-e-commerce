<?php

namespace App\Http\Resources\Admin;

use App\Models\CouponUsage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * CouponUsage: an order that used the coupon, with the order's discount.
 *
 * @mixin CouponUsage
 */
class AdminCouponUsageResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'order_id' => $this->order_id,
            'order_number' => $this->order->number,
            'user' => ['id' => $this->user->id, 'name' => $this->user->name],
            'status' => $this->status->value,
            'order_status' => $this->order->status->value,
            ...$this->order->couponTerms(),
            'discount_total' => $this->order->discount_total,
            'created_at' => $this->created_at?->toIso8601ZuluString(),
        ];
    }
}
