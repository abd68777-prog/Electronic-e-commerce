<?php

namespace App\Services\Pricing;

/**
 * The result of PricingService::priceLines(): every line in input order and the subtotal of the
 * lines that count toward it.
 */
final readonly class PricedCart
{
    /**
     * @param  list<PricedLine>  $lines
     */
    public function __construct(
        public array $lines,
        public string $subtotal,
    ) {}

    /**
     * @return array{lines: list<array<string, mixed>>, subtotal: string}
     */
    public function toArray(): array
    {
        return [
            'lines' => array_map(fn (PricedLine $line): array => $line->toArray(), $this->lines),
            'subtotal' => $this->subtotal,
        ];
    }
}
