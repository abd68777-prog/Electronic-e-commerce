<?php

namespace App\Http\Requests\Admin\Catalog;

use App\Enums\OptionDisplay;
use App\Models\OptionType;
use App\Models\OptionValue;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * AdminOptionValueInput. The Arabic name is unique within the type, and a swatch type
 * needs a #RRGGBB color on every value. In a type with a unit the name is a plain number; a value
 * that is not one yet may keep its name while other fields change.
 */
class OptionValueRequest extends FormRequest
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
        /** @var OptionType $type */
        $type = $this->route('optionType');
        /** @var OptionValue|null $value */
        $value = $this->route('value');

        $present = $value ? ['sometimes', 'required'] : ['required'];
        $isSwatch = $type->display === OptionDisplay::Swatch;
        $isNumber = $type->unit !== null && ($value === null || $this->input('name_ar') !== $value->name_ar);
        $colorRequired = $isSwatch && ($value === null || $value->color_hex === null);

        return [
            'name_ar' => [
                ...$present, 'string', 'max:60',
                ...($isNumber ? ['regex:'.OptionValue::NUMBER_PATTERN] : []),
                Rule::unique('option_values', 'name_ar')->where('option_type_id', $type->id)->ignore($value?->id),
            ],
            'name_en' => ['sometimes', 'nullable', 'string', 'max:60'],
            'color_hex' => [
                ...($colorRequired ? ['required'] : ($isSwatch ? ['sometimes', 'required'] : ['sometimes', 'nullable'])),
                'string', 'regex:/^#[0-9A-Fa-f]{6}$/',
            ],
            'is_hidden' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['name_ar.regex' => __('catalog.value_needs_number')];
    }
}
