<?php

namespace App\Http\Requests\Admin\Catalog;

use App\Services\Catalog\ProductService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * PATCH /admin/products/visibility: shows or hides several products at once.
 */
class ProductBulkVisibilityRequest extends FormRequest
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
            'ids' => ['required', 'array', 'min:1', 'max:'.ProductService::BULK_MAX],
            'ids.*' => ['required', 'integer', 'distinct', Rule::exists('products', 'id')],
            'is_visible' => ['required', 'boolean'],
        ];
    }
}
