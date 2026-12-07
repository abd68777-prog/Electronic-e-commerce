<?php

namespace App\Http\Controllers\Api\V1\Store;

use App\Http\Controllers\Controller;
use App\Http\Requests\Store\Cart\AddCartItemRequest;
use App\Http\Requests\Store\Cart\CartItemsRequest;
use App\Http\Requests\Store\Cart\UpdateCartItemRequest;
use App\Http\Resources\Store\CartResource;
use App\Services\Storefront\CartService;
use Illuminate\Http\Request;

/**
 * The guest cart preview and the account cart.
 */
class CartController extends Controller
{
    public function __construct(private readonly CartService $carts) {}

    public function preview(CartItemsRequest $request): CartResource
    {
        return CartResource::make($this->carts->preview($request->items()));
    }

    public function show(Request $request): CartResource
    {
        return CartResource::make($this->carts->show($request->user()));
    }

    public function add(AddCartItemRequest $request): CartResource
    {
        return CartResource::make($this->carts->add($request->user(), $request->integer('variant_id'), $request->integer('qty')));
    }

    public function update(UpdateCartItemRequest $request, int $id): CartResource
    {
        return CartResource::make($this->carts->updateQty($request->user(), $id, $request->integer('qty')));
    }

    public function destroy(Request $request, int $id): CartResource
    {
        return CartResource::make($this->carts->remove($request->user(), $id));
    }

    public function destroyUnavailable(Request $request): CartResource
    {
        return CartResource::make($this->carts->removeUnavailable($request->user()));
    }

    public function merge(CartItemsRequest $request): CartResource
    {
        return CartResource::make($this->carts->merge($request->user(), $request->items()));
    }
}
