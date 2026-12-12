<?php

namespace App\Http\Requests\Admin\Orders;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PriceType;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * GET /admin/orders filters. from/to are Damascus dates. status is one status or several
 * (status[]=CONFIRMED&status[]=PREPARING), matched with OR.
 */
class AdminOrderIndexRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if (is_string($this->query('status'))) {
            $this->merge(['status' => [$this->query('status')]]);
        }
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'status' => ['sometimes', 'array', 'min:1'],
            'status.*' => [Rule::enum(OrderStatus::class)],
            'type' => ['sometimes', Rule::enum(PriceType::class)],
            'payment_method' => ['sometimes', Rule::enum(PaymentMethod::class)],
            'governorate_id' => ['sometimes', 'integer'],
            'user_id' => ['sometimes', 'integer'],
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from'],
            'q' => ['sometimes', 'nullable', 'string', 'max:120'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function filters(): array
    {
        return $this->safe()->only(['status', 'type', 'payment_method', 'governorate_id', 'user_id', 'from', 'to', 'q']);
    }
}
