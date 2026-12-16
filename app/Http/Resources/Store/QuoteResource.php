<?php

namespace App\Http\Resources\Store;

use App\Services\ExchangeRateService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Quote. Wraps the array of CheckoutService::quote(); the lines have the CartLine shape. The pound
 * amounts use the current rate; the order keeps the rate of the moment it is placed.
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
        $fee = $this->resource['delivery_fee'];
        $rates = app(ExchangeRateService::class);

        return [
            'lines' => $cart['lines'],
            'subtotal' => $cart['subtotal'],
            'coupon' => $coupon === null ? null : [
                'code' => $coupon->coupon->code,
                'type' => $coupon->coupon->type->value,
                'pct' => $coupon->coupon->pct,
                'amount' => $coupon->coupon->amount,
                'max_discount' => $coupon->coupon->max_discount,
            ],
            'discount_total' => $this->resource['discount_total'],
            'delivery_fee' => $fee,
            'delivery_days_min' => $this->resource['delivery_days_min'],
            'delivery_days_max' => $this->resource['delivery_days_max'],
            'total' => $this->resource['total'],
            ...$rates->totalsAt($cart['subtotal'], bcsub($this->resource['total'], $fee ?? '0', 2), $fee, $rates->rate()),
            'exchange_rate' => $rates->rate(),
            'payment_method' => $this->resource['payment_method']->value,
            'quote_hash' => $this->resource['quote_hash'],
        ];
    }
}
