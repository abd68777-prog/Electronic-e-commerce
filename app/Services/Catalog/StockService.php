<?php

namespace App\Services\Catalog;

use App\Exceptions\ApiException;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Variant;
use App\Services\ProductDisplayService;
use Illuminate\Support\Collection;

/**
 * Stock per variant (REQ11, the owner's decision). Only variants with a stock_qty are tracked; NULL
 * is not tracked, as before. Confirming an order takes its items' quantities off their variants
 * (refused with 409 OUT_OF_STOCK when one is short, nothing taken); cancelling it gives back what
 * was taken (order_items.stock_taken). A variant at zero is not available; given stock back, it is
 * available again. Called inside OrderStateMachine's transition, after the order row is locked.
 */
class StockService
{
    public function __construct(private readonly ProductDisplayService $display) {}

    /**
     * @throws ApiException OUT_OF_STOCK with details.items, one per short item
     */
    public function take(Order $order): void
    {
        $items = $order->items()->whereNotNull('variant_id')->get();
        $variants = $this->lockTracked($items->pluck('variant_id'));

        if ($variants->isEmpty()) {
            return;
        }

        $wanted = $items->groupBy('variant_id')->map(fn (Collection $lines) => (int) $lines->sum('qty'));
        $short = $items->filter(fn (OrderItem $item) => $variants->has($item->variant_id) && $wanted[$item->variant_id] > $variants[$item->variant_id]->stock_qty);

        if ($short->isNotEmpty()) {
            throw ApiException::make('OUT_OF_STOCK', 409, [
                'items' => $short->map(fn (OrderItem $item) => [
                    'order_item_id' => $item->id,
                    'variant_id' => $item->variant_id,
                    'product_name' => app()->getLocale() === 'en' && filled($item->product_name_en) ? $item->product_name_en : $item->product_name_ar,
                    'qty' => $item->qty,
                    'stock_qty' => $variants[$item->variant_id]->stock_qty,
                ])->values()->all(),
            ]);
        }

        foreach ($variants as $variant) {
            $variant->stock_qty -= $wanted[$variant->id];

            if ($variant->stock_qty === 0) {
                $variant->is_available = false;
            }

            $variant->save();
        }

        foreach ($items as $item) {
            if ($variants->has($item->variant_id)) {
                $item->update(['stock_taken' => $item->qty]);
            }
        }

        $this->recompute($variants);
    }

    /**
     * Gives back what confirming the order took, to variants still tracked.
     */
    public function restore(Order $order): void
    {
        $items = $order->items()->where('stock_taken', '>', 0)->whereNotNull('variant_id')->get();

        if ($items->isEmpty()) {
            return;
        }

        $variants = $this->lockTracked($items->pluck('variant_id'));

        foreach ($items->groupBy('variant_id') as $variantId => $lines) {
            $variant = $variants->get($variantId);

            if ($variant === null) {
                continue;
            }

            if ($variant->stock_qty === 0) {
                $variant->is_available = true;
            }

            $variant->stock_qty += (int) $lines->sum('stock_taken');
            $variant->save();
        }

        OrderItem::query()->whereKey($items->modelKeys())->update(['stock_taken' => 0]);

        $this->recompute($variants);
    }

    /**
     * The tracked variants among these ids, locked, in id order (one lock order for everyone).
     *
     * @param  Collection<int, int>  $ids
     * @return Collection<int, Variant>
     */
    private function lockTracked(Collection $ids): Collection
    {
        if ($ids->isEmpty()) {
            return collect();
        }

        return Variant::query()
            ->whereKey($ids->unique()->values())
            ->whereNotNull('stock_qty')
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');
    }

    /**
     * @param  Collection<int, Variant>  $variants
     */
    private function recompute(Collection $variants): void
    {
        Product::query()->whereKey($variants->pluck('product_id')->unique()->values())->get()
            ->each(fn (Product $product) => $this->display->recompute($product));
    }
}
