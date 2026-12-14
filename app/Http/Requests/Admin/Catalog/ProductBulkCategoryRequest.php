<?php

namespace App\Http\Requests\Admin\Catalog;

use App\Services\Catalog\ProductService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * PATCH /admin/products/category: moves several products to one leaf category.
 */
class ProductBulkCategoryRequest extends FormRequest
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
            'category_id' => ['required', 'integer', Rule::exists('categories', 'id')],
        ];
    }
}
