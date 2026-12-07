<?php

namespace App\Http\Controllers\Api\V1\Store;

use App\Enums\PaymentMethod;
use App\Http\Controllers\Controller;
use App\Http\Requests\Store\Checkout\QuoteRequest;
use App\Http\Resources\Store\PaymentInfoResource;
use App\Http\Resources\Store\QuoteResource;
use App\Services\Storefront\CheckoutService;

/**
 * Checkout: payment details and the quote of the summary page.
 */
class CheckoutController extends Controller
{
    public function __construct(private readonly CheckoutService $checkout) {}

    public function paymentInfo(): PaymentInfoResource
    {
        return PaymentInfoResource::make($this->checkout->paymentInfo());
    }

    public function quote(QuoteRequest $request): QuoteResource
    {
        return QuoteResource::make($this->checkout->quote(
            $request->user(),
            $request->integer('governorate_id'),
            PaymentMethod::from($request->string('payment_method')->value()),
            $request->validated('coupon_code'),
        ));
    }
}
