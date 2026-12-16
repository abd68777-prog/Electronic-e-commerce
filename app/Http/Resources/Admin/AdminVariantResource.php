<?php

namespace App\Http\Resources\Admin;

use App\Auth\Abilities;
use App\Models\Variant;
use App\Services\Catalog\VariantService;
use App\Services\PricingService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * AdminVariant. Without prices.manage, wholesale_price and effective_wholesale_price are dropped.
 * Expects `values`, `product.category` and `product.optionTypes` loaded.
 *
 * @mixin Variant
 */
class AdminVariantResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $positions = $this->product->optionTypes->mapWithKeys(fn ($type) => [$type->id => (int) $type->pivot->position])->all();

        return [
            'id' => $this->id,
            'combination_key' => $this->combination_key,
            'barcode' => $this->barcode,
            'values' => $this->values->sortBy(fn ($value) => $positions[$value->option_type_id] ?? PHP_INT_MAX)->values()->map(fn ($value) => [
                'option_type_id' => $value->option_type_id,
                'option_value_id' => $value->id,
                'name_ar' => $value->label_ar,
            ])->all(),
            'label_ar' => VariantService::label($this->resource, $positions),
            'retail_price' => $this->retail_price,
            $this->mergeWhen((bool) $request->user()?->can(Abilities::PRICES_MANAGE), fn () => [
                'wholesale_price' => $this->wholesale_price,
                'effective_wholesale_price' => app(PricingService::class)->wholesaleFor($this->resource),
            ]),
            'compare_at_price' => $this->compare_at_price,
            'is_available' => $this->is_available,
            // Pieces left; null = not tracked (REQ11). Panel only, never in a store response.
            'stock_qty' => $this->stock_qty,
            'sort' => $this->sort,
            'status' => $this->status->value,
        ];
    }
}
