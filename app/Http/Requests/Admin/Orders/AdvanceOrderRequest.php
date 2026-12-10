<?php

namespace App\Http\Requests\Admin\Orders;

use App\Enums\OrderStatus;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AdvanceOrderRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'to' => ['required', Rule::in([OrderStatus::Preparing->value, OrderStatus::OutForDelivery->value, OrderStatus::Delivered->value])],
            'confirm' => ['sometimes', 'boolean'],
        ];
    }
}
