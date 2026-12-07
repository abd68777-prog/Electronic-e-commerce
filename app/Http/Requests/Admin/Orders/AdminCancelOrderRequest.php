<?php

namespace App\Http\Requests\Admin\Orders;

use App\Auth\Abilities;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * {reason, fraud?, block?}. Blocking needs customers.block, otherwise the whole request is
 * 403 FORBIDDEN and the order is not cancelled.
 */
class AdminCancelOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ! $this->boolean('block') || $this->user()->can(Abilities::CUSTOMERS_BLOCK);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'min:1', 'max:1000'],
            'fraud' => ['sometimes', 'boolean'],
            'block' => ['sometimes', 'boolean'],
        ];
    }
}
