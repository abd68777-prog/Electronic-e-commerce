<?php

namespace App\Http\Requests\Store\Cart;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /cart/items: CartItemInput. A variant that does not exist is VALIDATION_FAILED on variant_id.
 */
class AddCartItemRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'variant_id' => ['required', 'integer', Rule::exists('variants', 'id')],
            'qty' => ['required', 'integer', 'min:1', 'max:999'],
        ];
    }
}
