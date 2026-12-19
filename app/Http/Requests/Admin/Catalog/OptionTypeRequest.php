<?php

namespace App\Http\Requests\Admin\Catalog;

use App\Enums\OptionDisplay;
use App\Models\OptionType;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * AdminOptionTypeInput: name_ar is required on create; display defaults to button. With a unit the
 * values are plain numbers; unit_en needs a unit. has_images defaults to true for swatch, false otherwise.
 */
class OptionTypeRequest extends FormRequest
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
        $present = $this->route('optionType') instanceof OptionType ? ['sometimes', 'required'] : ['required'];

        return [
            'name_ar' => [...$present, 'string', 'max:60'],
            'name_en' => ['sometimes', 'nullable', 'string', 'max:60'],
            'unit' => ['sometimes', 'nullable', 'string', 'max:20', 'regex:/^[^\d\s]/u'],
            'unit_en' => ['sometimes', 'nullable', 'string', 'max:20', 'regex:/^[^\d\s]/u'],
            'unit_spaced' => ['sometimes', 'boolean'],
            'display' => ['sometimes', 'required', Rule::enum(OptionDisplay::class)],
            'has_images' => ['sometimes', 'boolean'],
        ];
    }
}
