<?php

namespace App\Http\Requests\Store\Cart;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /cart/preview and /cart/merge: the browser cart, up to 200 items.
 */
class CartItemsRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'items' => ['present', 'array', 'max:200'],
            'items.*' => ['array:variant_id,qty'],
            'items.*.variant_id' => ['required', 'integer', 'min:1'],
            'items.*.qty' => ['required', 'integer', 'min:1', 'max:999'],
        ];
    }

    /**
     * @return list<array{variant_id: int, qty: int}>
     */
    public function items(): array
    {
        return array_values($this->validated('items'));
    }
}
