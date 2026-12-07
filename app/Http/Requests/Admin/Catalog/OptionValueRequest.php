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
 * needs a #RRGGBB color on every value.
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
        $colorRequired = $isSwatch && ($value === null || $value->color_hex === null);

        return [
            'name_ar' => [
                ...$present, 'string', 'max:60',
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
}
