<?php

namespace App\Http\Resources\Admin;

use App\Models\Coupon;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Coupon.
 *
 * @mixin Coupon
 */
class AdminCouponResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'type' => $this->type->value,
            'pct' => $this->pct,
            'amount' => $this->amount,
            'max_discount' => $this->max_discount,
            'starts_at' => $this->starts_at?->toIso8601ZuluString(),
            'ends_at' => $this->ends_at?->toIso8601ZuluString(),
            'max_uses' => $this->max_uses,
            'uses_count' => $this->uses_count,
            'once_per_customer' => $this->once_per_customer,
            'min_subtotal' => $this->min_subtotal,
            'scope' => $this->scope->value,
            'applies_to' => $this->applies_to->value,
            'category_id' => $this->category_id,
            'category' => $this->category ? AdminRefResource::make($this->category)->resolve($request) : null,
            'is_active' => $this->is_active,
            'discount_total' => Money::format((string) ($this->discount_total ?? '0')),
            'created_at' => $this->created_at?->toIso8601ZuluString(),
        ];
    }
}
