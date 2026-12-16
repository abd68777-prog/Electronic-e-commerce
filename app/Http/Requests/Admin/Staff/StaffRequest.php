<?php

namespace App\Http\Requests\Admin\Staff;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A new staff member, or any field of one who has not used the invitation yet. The email is unique across every account (customers included).
 */
class StaffRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('email'))) {
            $this->merge(['email' => mb_strtolower(trim($this->input('email')))]);
        }
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $present = $this->isMethod('post') ? ['required'] : ['sometimes', 'required'];

        return [
            'name' => [...$present, 'string', 'max:120'],
            'email' => [...$present, 'string', 'email', 'max:190', Rule::unique('users', 'email')->ignore($this->route('id'))],
        ];
    }
}
