<?php

namespace App\Http\Controllers\Api\V1\Store;

use App\Http\Controllers\Controller;
use App\Http\Requests\Store\Checkout\PlaceOrderRequest;
use App\Http\Resources\Store\OrderResource;
use App\Services\Storefront\CheckoutService;
use Illuminate\Http\JsonResponse;

/**
 * The customer's orders in the store.
 */
class OrderController extends Controller
{
    public function __construct(private readonly CheckoutService $checkout) {}

    /**
     * 201 for a new order, 200 when the idempotency key was already used by this user.
     */
    public function store(PlaceOrderRequest $request): JsonResponse
    {
        $result = $this->checkout->placeOrder($request->user(), $request->safe()->except('receipt'), $request->file('receipt'));

        return OrderResource::make($result['order'])
            ->response()
            ->setStatusCode($result['created'] ? 201 : 200);
    }
}
