<?php

namespace App\Http\Requests\Admin\Customers;

use App\Services\CustomerService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * GET /admin/customers filters. from/to are Damascus dates on the sign-up date.
 */
class CustomerIndexRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'type' => ['sometimes', 'in:customer,trader'],
            'status' => ['sometimes', 'in:active,blocked'],
            'q' => ['sometimes', 'nullable', 'string', 'max:120'],
            'sort' => ['sometimes', 'in:'.implode(',', CustomerService::SORTS)],
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1'],
        ];
    }

    /**
     * @return array{type?: string, status?: string, q?: string, sort?: string, from?: string, to?: string}
     */
    public function filters(): array
    {
        return $this->safe()->only(['type', 'status', 'q', 'sort', 'from', 'to']);
    }
}
