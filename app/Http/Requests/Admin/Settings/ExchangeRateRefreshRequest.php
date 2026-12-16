<?php

namespace App\Http\Requests\Admin\Settings;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /admin/settings/exchange-rate/refresh: confirm applies a reading refused as a jump.
 */
class ExchangeRateRefreshRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return ['confirm' => ['sometimes', 'boolean']];
    }
}
