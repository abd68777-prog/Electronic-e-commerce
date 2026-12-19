<?php

namespace App\Http\Requests\Admin\Catalog;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * PATCH /admin/products/{id}/images/{imageId}: the values the picture shows (REQ15), option_value_ids
 * ([] for a general picture). The single option_value_id (or null) is still read when
 * option_value_ids is not sent.
 */
class ProductImageUpdateRequest extends FormRequest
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
            'option_value_ids' => ['sometimes', 'array'],
            'option_value_ids.*' => ['integer', 'distinct'],
            'option_value_id' => ['sometimes', 'nullable', 'integer'],
        ];
    }

    /**
     * One of the two must be sent.
     *
     * @return list<Closure(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if (! $this->has('option_value_ids') && ! $this->has('option_value_id')) {
                $validator->errors()->add('option_value_ids', __('validation.present', ['attribute' => 'option_value_ids']));
            }
        }];
    }

    /**
     * @return list<int>
     */
    public function optionValueIds(): array
    {
        if ($this->has('option_value_ids')) {
            return array_values(array_map('intval', $this->validated('option_value_ids')));
        }

        $value = $this->validated('option_value_id');

        return $value === null ? [] : [(int) $value];
    }
}
