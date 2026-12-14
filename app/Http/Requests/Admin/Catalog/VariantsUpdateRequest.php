<?php

namespace App\Http\Requests\Admin\Catalog;

use App\Auth\Abilities;
use App\Services\Catalog\VariantService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * {variants: AdminVariantUpdate[]} with only the changed fields of each variant. Any price field
 * needs prices.manage: a staff member who sends one is FORBIDDEN for the whole request, even
 * when the value did not change.
 */
class VariantsUpdateRequest extends FormRequest
{
    /** Fields only prices.manage may send: the prices, and the stock (REQ11, set like prices). */
    private const PRICE_FIELDS = ['retail_price', 'wholesale_price', 'compare_at_price', 'stock_qty'];

    private const MONEY = ['sometimes', 'nullable', 'string', 'regex:/^\d{1,8}\.\d{2}$/', 'not_regex:/^0+\.00$/'];

    public function authorize(): bool
    {
        $sendsPrice = collect($this->input('variants', []))
            ->contains(fn ($variant) => is_array($variant) && array_intersect_key($variant, array_flip(self::PRICE_FIELDS)) !== []);

        return ! $sendsPrice || $this->user()->can(Abilities::PRICES_MANAGE);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'variants' => ['required', 'array', 'min:1'],
            'variants.*.id' => ['required', 'integer', 'distinct'],
            'variants.*.retail_price' => self::MONEY,
            'variants.*.wholesale_price' => self::MONEY,
            'variants.*.compare_at_price' => self::MONEY,
            'variants.*.is_available' => ['sometimes', 'boolean'],
            'variants.*.stock_qty' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:1000000'],
            'variants.*.sort' => ['sometimes', 'integer', 'min:0'],
            'variants.*.barcode' => ['sometimes', 'nullable', 'string', 'regex:'.VariantService::BARCODE_PATTERN, 'distinct'],
        ];
    }
}
