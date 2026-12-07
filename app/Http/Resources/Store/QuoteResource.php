<?php

namespace App\Http\Resources\Store;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Quote. Wraps the array of CheckoutService::quote(); the lines have the CartLine shape.
 */
class QuoteResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $cart = CartResource::make($this->resource['cart'])->resolve($request);
        $coupon = $this->resource['coupon'];

        return [
            'lines' => $cart['lines'],
            'subtotal' => $cart['subtotal'],
            'coupon' => $coupon === null ? null : ['code' => $coupon->coupon->code, 'pct' => $coupon->pct],
            'discount_total' => $this->resource['discount_total'],
            'total' => $this->resource['total'],
            'payment_method' => $this->resource['payment_method']->value,
            'quote_hash' => $this->resource['quote_hash'],
        ];
    }
}
