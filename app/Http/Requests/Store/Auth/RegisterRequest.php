<?php

namespace App\Http\Requests\Store\Auth;

use App\Enums\UserType;
use App\Support\Phone;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\File;

class RegisterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge(array_filter([
            'email' => is_string($this->input('email')) ? mb_strtolower(trim($this->input('email'))) : null,
            'phone' => is_string($this->input('phone')) ? Phone::normalize($this->input('phone')) : null,
        ], fn ($value) => $value !== null));
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $isTrader = $this->input('type') === UserType::Trader->value;

        return [
            'type' => ['required', Rule::in([UserType::Customer->value, UserType::Trader->value])],
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'string', 'email', 'max:190', Rule::unique('users', 'email')],
            'password' => ['required', 'string', 'min:8'],
            // One account per phone, a blocked one's included (REQ9); compared after normalizing.
            'phone' => [Rule::requiredIf($isTrader), 'nullable', 'string', 'max:20', 'regex:'.Phone::PATTERN, Rule::unique('users', 'phone')],
            'locale' => ['nullable', Rule::in(['ar', 'en'])],

            'shop_name' => ['exclude_unless:type,trader', 'required', 'string', 'max:150'],
            'governorate_id' => ['exclude_unless:type,trader', 'required', 'integer', Rule::exists('governorates', 'id')],
            'district_id' => [
                'exclude_unless:type,trader', 'nullable', 'required_without:district_other', 'integer',
                Rule::exists('districts', 'id')->where('governorate_id', (int) $this->input('governorate_id')),
            ],
            'district_other' => ['exclude_unless:type,trader', 'nullable', 'required_without:district_id', 'string', 'max:120'],
            'address' => ['exclude_unless:type,trader', 'required', 'string', 'max:255'],
            'cr_image' => ['exclude_unless:type,trader', 'nullable', File::types(['jpg', 'jpeg', 'png', 'webp'])->max(5 * 1024)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'email.unique' => __('auth.email_taken'),
            'phone.unique' => __('auth.phone_taken'),
        ];
    }
}
