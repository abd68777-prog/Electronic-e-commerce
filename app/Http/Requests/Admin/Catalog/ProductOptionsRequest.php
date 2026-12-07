<?php

namespace App\Http\Requests\Admin\Catalog;

use App\Services\Catalog\VariantService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * ProductOptionsInput: up to two option types, in position order, each with its values.
 */
class ProductOptionsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'option_types' => ['present', 'array', 'max:'.VariantService::MAX_OPTION_TYPES],
            'option_types.*.option_type_id' => ['required', 'integer', 'distinct', Rule::exists('option_types', 'id')],
            'option_types.*.value_ids' => ['required', 'array', 'min:1'],
            'option_types.*.value_ids.*' => ['integer', 'distinct'],
            'confirm' => ['sometimes', 'boolean'],
        ];
    }
}
