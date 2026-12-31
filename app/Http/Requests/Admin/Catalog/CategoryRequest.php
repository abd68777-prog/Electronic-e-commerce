<?php

namespace App\Http\Requests\Admin\Catalog;

use App\Auth\Abilities;
use App\Models\Category;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * AdminCategoryInput: name_ar is required on create; every field is optional on edit.
 * The icon is a key from the storefront's own list, so only its form is checked (REQ22).
 * The wholesale fields need prices.manage: sending either one without it is FORBIDDEN.
 */
class CategoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        if ($this->hasAny(['wholesale_discount_pct', 'wholesale_min_qty'])) {
            return $this->user()->can(Abilities::PRICES_MANAGE);
        }

        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        /** @var Category|null $category */
        $category = $this->route('category');
        $present = $category ? ['sometimes', 'required'] : ['required'];

        return [
            'parent_id' => ['sometimes', 'nullable', 'integer', Rule::exists('categories', 'id')],
            'name_ar' => [...$present, 'string', 'max:120'],
            'name_en' => ['sometimes', 'nullable', 'string', 'max:120'],
            'slug' => ['sometimes', 'nullable', 'string', 'max:140', 'alpha_dash:ascii', Rule::unique('categories', 'slug')->ignore($category?->id)],
            'image_path' => ['sometimes', 'nullable', 'string', 'max:255'],
            'icon' => ['sometimes', 'nullable', 'string', 'max:40', 'regex:/\A[a-z0-9-]+\z/'],
            'is_visible' => ['sometimes', 'boolean'],
            'wholesale_discount_pct' => ['sometimes', 'nullable', 'numeric', 'decimal:0,2', 'between:0,90'],
            'wholesale_min_qty' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'seo_title_ar' => ['sometimes', 'nullable', 'string', 'max:255'],
            'seo_title_en' => ['sometimes', 'nullable', 'string', 'max:255'],
            'seo_desc_ar' => ['sometimes', 'nullable', 'string', 'max:500'],
            'seo_desc_en' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }
}
