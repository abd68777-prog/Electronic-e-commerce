<?php

namespace App\Http\Requests\Admin\Locations;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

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
            'sort' => ['sometimes', 'integer', 'min:0'],
            'name_ar' => ['sometimes', 'required', 'string', 'min:2', 'max:120'],
            'name_en' => ['sometimes', 'nullable', 'string', 'max:120'],
        ];
    }
}
