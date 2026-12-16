<?php

namespace App\Http\Requests\Admin\Coupons;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * GET /admin/coupons/code-available: the code typed so far, and the coupon being edited.
 */
class CouponCodeRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'max:40'],
            'except' => ['sometimes', 'nullable', 'integer'],
        ];
    }
}
