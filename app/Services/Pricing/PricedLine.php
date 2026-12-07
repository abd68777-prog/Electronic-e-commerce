<?php

namespace App\Services\Pricing;

use App\Enums\CartLineStatus;
use App\Enums\PriceType;

/**
 * One priced cart line. Unavailable and removed lines carry no price and stay out of the subtotal.
 */
final readonly class PricedLine
{
    /**
     * @param  array{qty_needed: int, wholesale_unit_price: string}|null  $wholesaleHint
     */
    public function __construct(
        public int $variantId,
        public int $qty,
        public CartLineStatus $status,
        public PriceType $priceType = PriceType::Retail,
        public ?string $unitPrice = null,
        public ?string $lineTotal = null,
        public ?array $wholesaleHint = null,
    ) {}

    public function countsTowardTotal(): bool
    {
        return $this->status === CartLineStatus::Ok;
    }

    /**
     * @return array{variant_id: int, qty: int, unit_price: ?string, price_type: string, line_total: ?string, status: string, wholesale_hint?: array{qty_needed: int, wholesale_unit_price: string}}
     */
    public function toArray(): array
    {
        $line = [
            'variant_id' => $this->variantId,
            'qty' => $this->qty,
            'unit_price' => $this->unitPrice,
            'price_type' => $this->priceType->value,
            'line_total' => $this->lineTotal,
            'status' => $this->status->value,
        ];

        if ($this->wholesaleHint !== null) {
            $line['wholesale_hint'] = $this->wholesaleHint;
        }

        return $line;
    }
}
