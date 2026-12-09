<?php

namespace App\Http\Requests\Admin\Settings;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * PaymentSettings: both switches are sent.
 */
class PaymentSettingsRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'cod' => ['required', 'boolean'],
            'shamcash' => ['required', 'boolean'],
        ];
    }
}
