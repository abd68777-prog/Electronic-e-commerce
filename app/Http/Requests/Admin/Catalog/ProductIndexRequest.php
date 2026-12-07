<?php

namespace App\Http\Requests\Admin\Catalog;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Filters of the admin product list.
 */
class ProductIndexRequest extends FormRequest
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
            'category_id' => ['sometimes', 'integer'],
            'brand_id' => ['sometimes', 'integer'],
            'is_visible' => ['sometimes', 'boolean'],
            'is_available' => ['sometimes', 'boolean'],
            'pending_pricing' => ['sometimes', 'boolean'],
            'incomplete' => ['sometimes', 'boolean'],
            'q' => ['sometimes', 'nullable', 'string', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function filters(): array
    {
        $filters = $this->safe()->only(['category_id', 'brand_id', 'q']);

        foreach (['is_visible', 'is_available', 'pending_pricing', 'incomplete'] as $flag) {
            if ($this->has($flag)) {
                $filters[$flag] = $this->boolean($flag);
            }
        }

        return $filters;
    }
}
