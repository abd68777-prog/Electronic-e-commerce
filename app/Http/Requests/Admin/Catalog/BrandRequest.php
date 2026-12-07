<?php

namespace App\Http\Requests\Admin\Catalog;

use App\Models\Brand;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * AdminBrandInput: name_ar is required on create; every field is optional on edit.
 */
class BrandRequest extends FormRequest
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
        /** @var Brand|null $brand */
        $brand = $this->route('brand');
        $present = $brand ? ['sometimes', 'required'] : ['required'];

        return [
            'name_ar' => [...$present, 'string', 'max:120'],
            'name_en' => ['sometimes', 'nullable', 'string', 'max:120'],
            'slug' => ['sometimes', 'nullable', 'string', 'max:140', 'alpha_dash:ascii', Rule::unique('brands', 'slug')->ignore($brand?->id)],
            'logo_path' => ['sometimes', 'nullable', 'string', 'max:255'],
            'is_visible' => ['sometimes', 'boolean'],
            'seo_title_ar' => ['sometimes', 'nullable', 'string', 'max:255'],
            'seo_title_en' => ['sometimes', 'nullable', 'string', 'max:255'],
            'seo_desc_ar' => ['sometimes', 'nullable', 'string', 'max:500'],
            'seo_desc_en' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }
}
