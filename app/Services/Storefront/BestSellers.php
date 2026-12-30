<?php

namespace App\Services\Storefront;

use App\Models\Product;
use App\Services\CustomerService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The best sellers (REQ20): products by the quantity sold in the last 90 days, by the order's date,
 * in confirmed orders and every later step, retail and wholesale alike; then the newest product.
 *
 * Only the order of the products leaves this class: the quantities are private. The ranking is
 * cached for an hour, and nothing refreshes it when an order changes.
 */
class BestSellers
{
    public const DAYS = 90;

    public const CACHE_KEY = 'best_sellers.product_ids';

    public const CACHE_SECONDS = 3600;

    /**
     * Keeps only the products sold in the period.
     *
     * @param  Builder<Product>  $products
     */
    public function filter(Builder $products): void
    {
        $products->whereIn('products.id', $this->ranking());
    }

    /**
     * Best seller first. Use it with filter().
     *
     * @param  Builder<Product>  $products
     */
    public function order(Builder $products): void
    {
        $ids = $this->ranking();

        if ($ids !== []) {
            // Integers from our own query, never input.
            $products->orderByRaw('FIELD(products.id, '.implode(',', $ids).')');
        }
    }

    /**
     * The ids of the products sold, best seller first.
     *
     * @return list<int>
     */
    private function ranking(): array
    {
        return Cache::remember(self::CACHE_KEY, self::CACHE_SECONDS, fn (): array => DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->whereIn('orders.status', CustomerService::CONFIRMED_STATUSES)
            ->where('orders.submitted_at', '>=', now()->subDays(self::DAYS))
            ->whereNotNull('order_items.product_id')
            ->groupBy('order_items.product_id')
            ->orderByRaw('SUM(order_items.qty) DESC')
            ->orderByDesc('order_items.product_id')
            ->pluck('order_items.product_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all());
    }
}
