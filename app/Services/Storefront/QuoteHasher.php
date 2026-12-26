<?php

namespace App\Services\Storefront;

/**
 * The quote_hash: sha256 of the canonical JSON of what the customer saw on the checkout summary.
 * POST /orders (T19) recomputes the quote and compares hashes with this same class.
 *
 * Canonical JSON: keys sorted, no spaces, unescaped unicode and slashes, amounts as strings. Lines
 * are [variant_id, qty, price_type, unit_price] sorted by variant_id, so the cart order does not count.
 */
final class QuoteHasher
{
    /**
     * @param  iterable<array{variant_id: int, qty: int, price_type: string, unit_price: string}>  $lines
     */
    public static function hash(iterable $lines, ?string $couponCode, string $discountTotal, string $total, string $paymentMethod, ?string $deliveryFee = null, ?string $totalSyp = null): string
    {
        $rows = [];

        foreach ($lines as $line) {
            $rows[] = [(int) $line['variant_id'], (int) $line['qty'], (string) $line['price_type'], (string) $line['unit_price']];
        }

        usort($rows, fn (array $a, array $b) => $a[0] <=> $b[0]);

        return hash('sha256', self::canonical([
            'lines' => $rows,
            'coupon_code' => $couponCode === null ? null : mb_strtoupper(trim($couponCode)),
            'discount_total' => $discountTotal,
            'total' => $total,
            'total_syp' => $totalSyp,
            'payment_method' => $paymentMethod,
            // Only when set, so an unset fee (agreed by phone) and a free one (0.00) differ.
            ...($deliveryFee === null ? [] : ['delivery_fee' => $deliveryFee]),
        ]));
    }

    /**
     * @param  array<array-key, mixed>  $value
     */
    private static function canonical(array $value): string
    {
        return json_encode(self::sortKeys($value), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private static function sortKeys(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(self::sortKeys(...), $value);
    }
}
