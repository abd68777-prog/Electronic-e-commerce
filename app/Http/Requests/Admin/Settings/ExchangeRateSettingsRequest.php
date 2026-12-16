<?php

namespace App\Http\Requests\Admin\Settings;

use App\Services\ExchangeRateService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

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
            'margin_pct' => ['sometimes', 'nullable', 'decimal:0,2', 'min:-20', 'max:20'],
            'min_rate' => ['sometimes', 'nullable', 'decimal:0,2', 'min:1', 'max:100000'],
            'max_rate' => ['sometimes', 'nullable', 'decimal:0,2', 'min:1', 'max:100000'],
        ];
    }

    /**
     * A bound not sent keeps its saved value, so the two are checked together.
     *
     * @return list<callable>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $saved = app(ExchangeRateService::class)->settings();
            $min = $this->input('min_rate', $saved['min_rate']);
            $max = $this->input('max_rate', $saved['max_rate']);

            if ($validator->errors()->isEmpty() && $min !== null && $max !== null && bccomp((string) $min, (string) $max, 2) > 0) {
                $validator->errors()->add('max_rate', __('validation.gte.numeric', ['attribute' => __('validation.attributes.max_rate'), 'value' => $min]));
            }
        }];
    }
}
