<?php

namespace App\Http\Requests\Admin\Coupons;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Filters of the admin coupon list: part of the code, and active or not.
 */
class CouponIndexRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'q' => ['sometimes', 'nullable', 'string', 'max:40'],
            'is_active' => ['sometimes', 'boolean'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1'],
        ];
    }

    /**
     * @return array{q?: ?string, is_active?: bool}
     */
    public function filters(): array
    {
        $filters = $this->safe()->only(['q']);

        if ($this->has('is_active')) {
            $filters['is_active'] = $this->boolean('is_active');
        }

        return $filters;
    }
}
