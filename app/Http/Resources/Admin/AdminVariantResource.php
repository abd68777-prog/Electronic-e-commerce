<?php

namespace App\Http\Resources\Admin;

use App\Auth\Abilities;
use App\Models\Variant;
use App\Services\PricingService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * AdminVariant. Without prices.manage, wholesale_price and effective_wholesale_price are dropped.
 * Expects `values.optionType` and `product.category` loaded.
 *
 * @mixin Variant
 */
class AdminVariantResource extends JsonResource
{
    public const DEFAULT_LABEL = 'الافتراضي';

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $values = $this->values->sortBy(fn ($value) => $value->optionType?->sort)->values();

        return [
            'id' => $this->id,
            'combination_key' => $this->combination_key,
            'values' => $values->map(fn ($value) => [
                'option_type_id' => $value->option_type_id,
                'option_value_id' => $value->id,
                'name_ar' => $value->name_ar,
            ])->all(),
            'label_ar' => $values->isEmpty() ? self::DEFAULT_LABEL : $values->pluck('name_ar')->implode(' / '),
            'retail_price' => $this->retail_price,
            $this->mergeWhen((bool) $request->user()?->can(Abilities::PRICES_MANAGE), fn () => [
                'wholesale_price' => $this->wholesale_price,
                'effective_wholesale_price' => app(PricingService::class)->wholesaleFor($this->resource),
            ]),
            'compare_at_price' => $this->compare_at_price,
            'is_available' => $this->is_available,
            'sort' => $this->sort,
            'status' => $this->status->value,
        ];
    }
}
