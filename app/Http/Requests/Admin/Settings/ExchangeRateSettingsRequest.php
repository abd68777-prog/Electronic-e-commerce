<?php

namespace App\Http\Requests\Admin\Settings;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * ExchangeRateSettings: SP Today with an optional margin (auto), or a manual rate in new pounds.
 */
class ExchangeRateSettingsRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'mode' => ['required', 'string', 'in:auto,manual'],
            'manual_rate' => ['nullable', 'required_if:mode,manual', 'decimal:0,2', 'min:1', 'max:100000'],
            'margin_pct' => ['sometimes', 'nullable', 'decimal:0,2', 'min:0', 'max:20'],
        ];
    }
}
