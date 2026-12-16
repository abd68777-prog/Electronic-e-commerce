<?php

namespace App\Http\Requests\Admin\Locations;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use Smartlife\Locations\Models\Governorate;

/**
 * PATCH /admin/governorates/{id}: every field is optional.
 */
class GovernorateRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'delivery_enabled' => ['sometimes', 'boolean'],
            'delivery_fee' => ['sometimes', 'nullable', 'regex:/^\d{1,8}(\.\d{1,2})?$/', 'numeric', 'min:0'],
            'delivery_days_min' => ['sometimes', 'nullable', 'integer', 'between:0,90'],
            'delivery_days_max' => ['sometimes', 'nullable', 'integer', 'between:0,90'],
            'sort' => ['sometimes', 'integer', 'min:0'],
            'name_ar' => ['sometimes', 'required', 'string', 'min:2', 'max:120'],
            'name_en' => ['sometimes', 'nullable', 'string', 'max:120'],
        ];
    }

    /**
     * The days are checked together with the saved ones, since a PATCH may send only one of them.
     *
     * @return list<callable>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            /** @var Governorate $governorate */
            $governorate = $this->route('governorate');
            $min = $this->input('delivery_days_min', $governorate->delivery_days_min);
            $max = $this->input('delivery_days_max', $governorate->delivery_days_max);

            if ($validator->errors()->isEmpty() && $min !== null && $max !== null && (int) $min > (int) $max) {
                $validator->errors()->add('delivery_days_max', __('validation.gte.numeric', ['attribute' => __('validation.attributes.delivery_days_max'), 'value' => $min]));
            }
        }];
    }
}
