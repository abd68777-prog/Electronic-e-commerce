<?php

namespace App\Http\Requests\Admin\Locations;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Smartlife\Locations\Models\District;

/**
 * AdminDistrictInput: governorate_id and name_ar are required on create. name_ar is unique
 * within the (new) governorate; the collation ignores case.
 */
class DistrictRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        /** @var District|null $district */
        $district = $this->route('district');
        $present = $district ? ['sometimes', 'required'] : ['required'];
        $governorateId = (int) ($this->input('governorate_id') ?? $district?->governorate_id);

        return [
            'governorate_id' => [...$present, 'integer', Rule::exists('governorates', 'id')],
            'name_ar' => [
                ...$present, 'string', 'min:2', 'max:120',
                Rule::unique('districts', 'name_ar')->where('governorate_id', $governorateId)->ignore($district?->id),
            ],
            'name_en' => ['sometimes', 'nullable', 'string', 'max:120'],
            'is_visible' => ['sometimes', 'boolean'],
            // On create only: the text a customer typed that this district was made from.
            'from_text' => $district ? ['exclude'] : ['sometimes', 'nullable', 'string', 'max:120'],
        ];
    }

    /**
     * A move keeps the name, which must also be free in the new governorate.
     */
    protected function prepareForValidation(): void
    {
        $district = $this->route('district');

        if ($district instanceof District && $this->has('governorate_id') && ! $this->has('name_ar')) {
            $this->merge(['name_ar' => $district->name_ar]);
        }
    }
}
