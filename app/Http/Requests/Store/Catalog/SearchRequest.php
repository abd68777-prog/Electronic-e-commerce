<?php

namespace App\Http\Requests\Store\Catalog;

use App\Services\Storefront\ProductFilters;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

/**
 * GET /search and /search/facets: the query q (2 to 100 characters) and the listing filters.
 * The sort adds relevance, the default.
 */
class SearchRequest extends ProductListRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'q' => ['required', 'string', 'min:2', 'max:100'],
            'sort' => ['sometimes', Rule::in(ProductFilters::SEARCH_SORTS)],
        ];
    }

    public function filters(): ProductFilters
    {
        return ProductFilters::fromInput(['sort' => 'relevance', ...$this->validated()]);
    }

    public function searchQuery(): string
    {
        return $this->validated('q');
    }
}
