<?php

namespace App\Http\Requests\Store\Account;

use App\Support\Phone;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateMeRequest extends FormRequest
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
     * A trader (or an applicant) must keep a phone number, so they cannot clear it.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $needsPhone = $this->user()->traderProfile()->exists();

        return [
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'phone' => ['sometimes', $needsPhone ? 'required' : 'nullable', 'string', 'max:20', 'regex:'.Phone::PATTERN, Rule::unique('users', 'phone')->ignore($this->user()->id)],
            'locale' => ['sometimes', 'required', Rule::in(['ar', 'en'])],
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
