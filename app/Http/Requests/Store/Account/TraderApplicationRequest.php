<?php

namespace App\Http\Requests\Store\Account;

use App\Support\Phone;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\File;

/**
 * ShopInput plus phone (required when the account has none) and an optional CR image.
 */
class TraderApplicationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('phone'))) {
            $this->merge(['phone' => Phone::normalize($this->input('phone'))]);
        }
    }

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
            'phone' => [Rule::requiredIf($this->user()->phone === null), 'nullable', 'string', 'max:20', 'regex:'.Phone::PATTERN, Rule::unique('users', 'phone')->ignore($this->user()->id)],
            'cr_image' => ['nullable', File::types(['jpg', 'jpeg', 'png', 'webp'])->max(5 * 1024)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'phone.unique' => __('auth.phone_taken'),
        ];
    }
}
