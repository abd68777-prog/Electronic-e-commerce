<?php

namespace App\Http\Requests\Admin\Catalog;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * PATCH /admin/products/{id}/images/{imageId}: link the image to an option value, or null.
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
            'option_value_id' => ['present', 'nullable', 'integer'],
        ];
    }

    public function optionValueId(): ?int
    {
        $value = $this->validated('option_value_id');

        return $value === null ? null : (int) $value;
    }
}
