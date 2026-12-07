<?php

namespace App\Http\Resources\Store;

use App\Enums\CartLineStatus;
use App\Http\Resources\Concerns\LocalizedName;
use App\Models\OptionType;
use App\Models\OptionValue;
use App\Models\ProductImage;
use App\Models\Variant;
use App\Services\Pricing\PricedLine;
use App\Support\ImageUrls;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Cart. Wraps the array CartService returns. wholesale_hint is present only when PricingService
 * gave one, which it does for an approved trader only.
 */
class CartResource extends JsonResource
{
    use LocalizedName;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'lines' => array_map(fn (array $line) => $this->line($line), $this->resource['lines']),
            'subtotal' => $this->resource['subtotal'],
            'item_count' => $this->resource['item_count'],
            'has_blocking_lines' => $this->resource['has_blocking_lines'],
        ];
    }

    /**
     * @param  array{id: ?int, variant: Variant, priced: PricedLine, status: CartLineStatus, previous_unit_price: ?string, compare_at_price: ?string}  $line
     * @return array<string, mixed>
     */
    private function line(array $line): array
    {
        $variant = $line['variant'];
        $priced = $line['priced'];
        $product = $variant->product;
        $image = $this->image($variant);

        $view = [
            'id' => $line['id'],
            'variant_id' => $variant->id,
            'qty' => $priced->qty,
            'product' => [
                'id' => $product->id,
                'slug' => $product->slug,
                'name' => $this->localized($product->name_ar, $product->name_en),
                'image' => $image ? ImageUrls::fromBase($image->path_base, $image->width, $image->height) : null,
            ],
            'variant_label' => $this->label($variant),
            'status' => $line['status']->value,
            'unit_price' => $priced->unitPrice,
            'price_type' => $priced->priceType->value,
            'line_total' => $priced->lineTotal,
            'previous_unit_price' => $line['previous_unit_price'],
            'compare_at_price' => $line['compare_at_price'],
        ];

        if ($priced->wholesaleHint !== null) {
            $view['wholesale_hint'] = $priced->wholesaleHint;
        }

        return $view;
    }

    /**
     * The values in the order of their option type on the product, or null without options.
     */
    private function label(Variant $variant): ?string
    {
        if ($variant->values->isEmpty()) {
            return null;
        }

        $positions = $variant->product->optionTypes->mapWithKeys(fn (OptionType $type) => [$type->id => (int) $type->pivot->position])->all();

        return $variant->values
            ->sortBy(fn (OptionValue $value) => [$positions[$value->option_type_id] ?? PHP_INT_MAX, $value->option_type_id])
            ->map(fn (OptionValue $value) => $this->localized($value->name_ar, $value->name_en))
            ->implode(' / ');
    }

    /**
     * The image of the variant's colour, else the first general image, else the first one.
     */
    private function image(Variant $variant): ?ProductImage
    {
        $images = $variant->product->images;
        $valueIds = $variant->values->modelKeys();

        return $images->first(fn (ProductImage $image) => in_array($image->option_value_id, $valueIds, true))
            ?? $images->firstWhere('option_value_id', null)
            ?? $images->first();
    }
}
