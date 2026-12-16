<?php

namespace App\Http\Requests\Admin\Coupons;

use App\Enums\CouponAppliesTo;
use App\Enums\CouponScope;
use App\Enums\CouponType;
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
        $isFixed = $this->input('type', $coupon?->type->value) === CouponType::Fixed->value;
        $money = ['nullable', 'regex:/^\d{1,8}(\.\d{1,2})?$/', 'numeric', 'gt:0'];
        // The field of the coupon's type is needed, unless the saved coupon already has it.
        $valueOf = fn (bool $used, ?string $saved) => ! $used ? ['sometimes'] : ($saved === null ? ['required'] : ['sometimes', 'required']);

        return [
            'code' => [$required, 'string', 'min:3', 'max:40', 'regex:/^[A-Z0-9-]+$/', Rule::unique('coupons', 'code')->ignore($coupon?->id)],
            'type' => ['sometimes', Rule::enum(CouponType::class)],
            'pct' => [...$valueOf(! $isFixed, $coupon?->pct), 'nullable', 'regex:/^\d{1,2}(\.\d{1,2})?$/', 'numeric', 'between:1,90'],
            'amount' => [...$valueOf($isFixed, $coupon?->amount), ...$money],
            'max_discount' => ['sometimes', ...$money],
            'starts_at' => ['sometimes', 'nullable', 'date'],
            'ends_at' => ['sometimes', 'nullable', 'date', Rule::when($this->filled('starts_at'), ['after:starts_at'])],
            'max_uses' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'once_per_customer' => ['sometimes', 'boolean'],
            'min_subtotal' => ['sometimes', 'nullable', 'regex:/^\d{1,8}(\.\d{1,2})?$/', 'numeric', 'gt:0'],
            'scope' => ['sometimes', Rule::enum(CouponScope::class)],
            'applies_to' => ['sometimes', Rule::enum(CouponAppliesTo::class)],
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
