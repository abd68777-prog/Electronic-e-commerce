<?php

namespace App\Http\Requests\Admin\Customers;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * ShopInput, for converting a customer to a trader by hand.
 */
class ShopRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'shop_name' => ['required', 'string', 'max:150'],
            'governorate_id' => ['required', 'integer', Rule::exists('governorates', 'id')],
            'district_id' => [
                'nullable', 'required_without:district_other', 'integer',
                Rule::exists('districts', 'id')->where('governorate_id', (int) $this->input('governorate_id')),
            ],
            'district_other' => ['nullable', 'required_without:district_id', 'string', 'max:120'],
            'address' => ['required', 'string', 'max:255'],
        ];
    }
}
