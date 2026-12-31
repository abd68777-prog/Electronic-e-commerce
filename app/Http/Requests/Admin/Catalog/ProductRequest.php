<?php

namespace App\Http\Requests\Admin\Catalog;

use App\Auth\Abilities;
use App\Models\Product;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * AdminProductInput: category_id and name_ar are required on create; every field is optional
 * on edit. The wholesale fields need prices.manage: sending either one without it is FORBIDDEN.
 */
class ProductRequest extends FormRequest
{
    public function authorize(): bool
    {
        if ($this->hasAny(['wholesale_excluded', 'wholesale_min_qty'])) {
            return $this->user()->can(Abilities::PRICES_MANAGE);
        }

        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        /** @var Product|null $product */
        $product = $this->route('product');
        $present = $product ? ['sometimes', 'required'] : ['required'];

        return [
            'category_id' => [...$present, 'integer', Rule::exists('categories', 'id')],
            'brand_id' => ['sometimes', 'nullable', 'integer', Rule::exists('brands', 'id')],
            'name_ar' => [...$present, 'string', 'max:200'],
            'name_en' => ['sometimes', 'nullable', 'string', 'max:200'],
            'slug' => ['sometimes', 'nullable', 'string', 'max:220', 'alpha_dash:ascii', Rule::unique('products', 'slug')->ignore($product?->id)],
            'model_number' => ['sometimes', 'nullable', 'string', 'max:80'],
            'video_url' => ['sometimes', 'nullable', 'string', 'max:255', 'url:https'],
            'description_ar' => ['sometimes', 'nullable', 'string', 'max:65000'],
            'description_en' => ['sometimes', 'nullable', 'string', 'max:65000'],
            'warranty_ar' => ['sometimes', 'nullable', 'string', 'max:120'],
            'warranty_en' => ['sometimes', 'nullable', 'string', 'max:120'],
            'is_featured' => ['sometimes', 'boolean'],
            'featured_sort' => ['sometimes', 'integer'],
            'is_offer' => ['sometimes', 'boolean'],
            'coming_soon' => ['sometimes', 'boolean'],
            'wholesale_excluded' => ['sometimes', 'boolean'],
            'wholesale_min_qty' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'seo_title_ar' => ['sometimes', 'nullable', 'string', 'max:255'],
            'seo_title_en' => ['sometimes', 'nullable', 'string', 'max:255'],
            'seo_desc_ar' => ['sometimes', 'nullable', 'string', 'max:500'],
            'seo_desc_en' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }
}
