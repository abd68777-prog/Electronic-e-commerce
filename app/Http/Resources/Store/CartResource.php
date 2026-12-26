<?php

namespace App\Http\Resources\Store;

use App\Enums\CartLineStatus;
use App\Http\Resources\Concerns\LocalizedName;
use App\Models\Variant;
use App\Services\ExchangeRateService;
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
            'subtotal_syp' => app(ExchangeRateService::class)->toSyp($this->resource['subtotal']),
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
        $image = $variant->displayImage();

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
            'variant_label' => $variant->optionLabel(app()->getLocale()),
            'status' => $line['status']->value,
            'unit_price' => $priced->unitPrice,
            'price_type' => $priced->priceType->value,
            'line_total' => $priced->lineTotal,
            'previous_unit_price' => $line['previous_unit_price'],
            'compare_at_price' => $line['compare_at_price'],
        ];

        $rates = app(ExchangeRateService::class);
        $view = $rates->withSyp($view, ['unit_price', 'line_total', 'previous_unit_price', 'compare_at_price']);

        if ($priced->wholesaleHint !== null) {
            $view['wholesale_hint'] = $rates->withSyp($priced->wholesaleHint, ['wholesale_unit_price']);
        }

        return $view;
    }
}
