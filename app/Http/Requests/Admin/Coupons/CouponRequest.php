<?php

namespace App\Http\Requests\Admin\Coupons;

use App\Enums\CouponScope;
use App\Models\Coupon;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * CouponInput for POST (code and pct required) and PATCH /admin/coupons/{id}. The code is
 * compared in upper case.
 */
class CouponRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('code'))) {
            $this->merge(['code' => mb_strtoupper(trim($this->input('code')))]);
        }
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $creating = $this->isMethod('post');
        /** @var Coupon|null $coupon */
        $coupon = $this->route('coupon');
        $required = $creating ? 'required' : 'sometimes';

        return [
            'code' => [$required, 'string', 'min:3', 'max:40', 'regex:/^[A-Z0-9-]+$/', Rule::unique('coupons', 'code')->ignore($coupon?->id)],
            'pct' => [$required, 'regex:/^\d{1,2}(\.\d{1,2})?$/', 'numeric', 'between:1,90'],
            'starts_at' => ['sometimes', 'nullable', 'date'],
            'ends_at' => ['sometimes', 'nullable', 'date', Rule::when($this->filled('starts_at'), ['after:starts_at'])],
            'max_uses' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'once_per_customer' => ['sometimes', 'boolean'],
            'min_subtotal' => ['sometimes', 'nullable', 'regex:/^\d{1,8}(\.\d{1,2})?$/', 'numeric', 'gt:0'],
            'scope' => ['sometimes', Rule::enum(CouponScope::class)],
            'category_id' => [
                Rule::requiredIf(fn () => $this->input('scope') === CouponScope::Category->value),
                'nullable',
                'integer',
                Rule::exists('categories', 'id'),
            ],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
