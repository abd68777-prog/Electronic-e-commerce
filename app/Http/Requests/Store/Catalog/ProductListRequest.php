<?php

namespace App\Http\Requests\Store\Catalog;

use App\Services\Storefront\ProductFilters;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The query of a store product listing or its facets. per_page above 48 is cut to 48 (PerPage::store).
 */
class ProductListRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'category' => [Rule::excludeIf(! $this->routeIs('store.brands.*')), 'sometimes', 'string', 'max:255'],
            'brand' => ['sometimes', 'array'],
            'brand.*' => ['integer'],
            'price_min' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'price_max' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'available' => ['sometimes', 'boolean'],
            'offers' => [Rule::excludeIf(! $this->routeIs('store.products.*')), 'sometimes', 'boolean'],
            'best_sellers' => [Rule::excludeIf(! $this->routeIs('store.products.*')), 'sometimes', 'boolean'],
            'opt' => ['sometimes', 'array'],
            'opt.*' => ['array'],
            'opt.*.*' => ['integer'],
            'sort' => ['sometimes', Rule::in(ProductFilters::SORTS)],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
    }

    public function filters(): ProductFilters
    {
        return ProductFilters::fromInput($this->validated());
    }
}
