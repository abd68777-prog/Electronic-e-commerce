<?php

namespace App\Services;

use App\Enums\CartLineStatus;
use App\Enums\PriceType;
use App\Enums\TraderStatus;
use App\Enums\UserStatus;
use App\Enums\UserType;
use App\Enums\VariantStatus;
use App\Models\Category;
use App\Models\Product;
use App\Models\TraderProfile;
use App\Models\User;
use App\Models\Variant;
use App\Services\Pricing\PricedCart;
use App\Services\Pricing\PricedLine;
use App\Support\Money;

/**
 * The only place that decides which price a user gets: retail or wholesale, the wholesale
 * minimum quantity, and the pricing of a whole cart. Wholesale prices never leave this
 * service for anyone but an approved trader.
 */
class PricingService
{
    private const WORK_SCALE = 10;

    /**
     * An approved trader: type trader, trader profile approved and the account not blocked. The
     * profile status is read from the database on every call, so a suspension applies from the
     * trader's next request without signing them out.
     */
    public function isApprovedTrader(?User $user): bool
    {
        if ($user === null || $user->type !== UserType::Trader || $user->status === UserStatus::Blocked) {
            return false;
        }

        return TraderProfile::query()
            ->where('user_id', $user->id)
            ->where('status', TraderStatus::Approved)
            ->exists();
    }

    /**
     * The wholesale price of a variant, first rule that applies: excluded product → null, manual
     * wholesale price, the subcategory's discount %, the parent category's discount %, otherwise null.
     */
    public function wholesaleFor(Variant $variant): ?string
    {
        $product = $variant->product;

        if ($product->wholesale_excluded) {
            return null;
        }

        if ($variant->wholesale_price !== null) {
            return $variant->wholesale_price;
        }

        $pct = $this->categoryValue($product->category, 'wholesale_discount_pct');

        if ($pct === null || $variant->retail_price === null) {
            return null;
        }

        $factor = bcsub('1', bcdiv((string) $pct, '100', self::WORK_SCALE), self::WORK_SCALE);

        return Money::round(bcmul($variant->retail_price, $factor, self::WORK_SCALE));
    }

    /**
     * The wholesale minimum quantity: the product's, then the subcategory's, then the parent's, else 1.
     */
    public function minQtyFor(Product $product): int
    {
        return (int) ($product->wholesale_min_qty
            ?? $this->categoryValue($product->category, 'wholesale_min_qty')
            ?? 1);
    }

    /**
     * The price a viewer sees for one variant. Retail viewers get the compare-at price and discount
     * when it is above the price; approved traders get the wholesale price (when there is one) and
     * the minimum quantity, never the compare-at price.
     *
     * @return array{price: ?string, price_type: string, compare_at_price?: string, discount_pct?: int, wholesale_min_qty?: int}
     */
    public function priceForViewer(Variant $variant, ?User $user): array
    {
        return $this->priceForVariant($variant, $this->isApprovedTrader($user));
    }

    /**
     * priceForViewer() when the caller already knows whether the viewer is an approved trader.
     *
     * @return array{price: ?string, price_type: string, compare_at_price?: string, discount_pct?: int, wholesale_min_qty?: int}
     */
    public function priceForVariant(Variant $variant, bool $approvedTrader): array
    {
        if ($approvedTrader) {
            $wholesale = $this->wholesaleFor($variant);

            return [
                'price' => $wholesale ?? $variant->retail_price,
                'price_type' => ($wholesale !== null ? PriceType::Wholesale : PriceType::Retail)->value,
                'wholesale_min_qty' => $this->minQtyFor($variant->product),
            ];
        }

        return $this->retailView($variant->retail_price, $variant->compare_at_price);
    }

    /**
     * The card price of a product, read from its precomputed display_* columns (no pricing per
     * request): the display wholesale price for an approved trader when there is one, else retail.
     *
     * @return array{price: ?string, price_type: string, compare_at_price?: string, discount_pct?: int}
     */
    public function displayPriceFor(Product $product, bool $approvedTrader): array
    {
        if ($approvedTrader) {
            $wholesale = $product->display_wholesale_price;

            return [
                'price' => $wholesale ?? $product->display_retail_price,
                'price_type' => ($wholesale !== null ? PriceType::Wholesale : PriceType::Retail)->value,
            ];
        }

        return $this->retailView($product->display_retail_price, $product->display_compare_at_price);
    }

    /**
     * The SQL expression of the card price a viewer sees, for price filters, facets and sorting.
     */
    public function displayPriceColumn(bool $approvedTrader): string
    {
        return $approvedTrader
            ? 'COALESCE(products.display_wholesale_price, products.display_retail_price)'
            : 'products.display_retail_price';
    }

    /**
     * Prices cart lines. For an approved trader the wholesale minimum is checked per product by adding
     * up the quantities of all its sellable lines; a product below its minimum is priced retail with a
     * hint, while the rest of the cart stays wholesale. Unavailable and removed lines carry no price
     * and count neither toward the subtotal nor toward a product's quantity.
     *
     * @param  iterable<array{variant_id: int, qty: int}>  $lines
     */
    public function priceLines(?User $user, iterable $lines): PricedCart
    {
        $lines = collect($lines)->map(fn (array $line): array => [
            'variant_id' => (int) $line['variant_id'],
            'qty' => (int) $line['qty'],
        ])->values();

        $variants = Variant::query()
            ->with('product.category.parent')
            ->whereKey($lines->pluck('variant_id')->unique()->all())
            ->get()
            ->keyBy('id');

        $statuses = $lines->map(fn (array $line): CartLineStatus => $this->lineStatus($variants->get($line['variant_id'])));

        // A tracked variant cannot be asked for more than it has left (REQ12), counting every line of it.
        $wanted = [];
        foreach ($lines as $index => $line) {
            if ($statuses[$index] === CartLineStatus::Ok) {
                $wanted[$line['variant_id']] = ($wanted[$line['variant_id']] ?? 0) + $line['qty'];
            }
        }
        $statuses = $statuses->map(function (CartLineStatus $status, int $index) use ($lines, $variants, $wanted): CartLineStatus {
            $stock = $variants->get($lines[$index]['variant_id'])?->stock_qty;

            return $status === CartLineStatus::Ok && $stock !== null && $wanted[$lines[$index]['variant_id']] > $stock
                ? CartLineStatus::NotEnoughStock
                : $status;
        });

        $isApprovedTrader = $this->isApprovedTrader($user);
        $qtyPerProduct = [];

        if ($isApprovedTrader) {
            foreach ($lines as $index => $line) {
                if ($statuses[$index] === CartLineStatus::Ok) {
                    $productId = $variants[$line['variant_id']]->product_id;
                    $qtyPerProduct[$productId] = ($qtyPerProduct[$productId] ?? 0) + $line['qty'];
                }
            }
        }

        $priced = [];
        $subtotal = '0.00';

        foreach ($lines as $index => $line) {
            if ($statuses[$index] !== CartLineStatus::Ok) {
                $priced[] = new PricedLine($line['variant_id'], $line['qty'], $statuses[$index]);

                continue;
            }

            $variant = $variants[$line['variant_id']];
            $unitPrice = $variant->retail_price;
            $priceType = PriceType::Retail;
            $hint = null;

            if ($isApprovedTrader && ($wholesale = $this->wholesaleFor($variant)) !== null) {
                $minQty = $this->minQtyFor($variant->product);
                $productQty = $qtyPerProduct[$variant->product_id];

                if ($productQty >= $minQty) {
                    $unitPrice = $wholesale;
                    $priceType = PriceType::Wholesale;
                } else {
                    $hint = ['qty_needed' => $minQty - $productQty, 'wholesale_unit_price' => $wholesale];
                }
            }

            $lineTotal = bcmul($unitPrice, (string) $line['qty'], 2);
            $subtotal = bcadd($subtotal, $lineTotal, 2);

            $priced[] = new PricedLine($line['variant_id'], $line['qty'], CartLineStatus::Ok, $priceType, $unitPrice, $lineTotal, $hint);
        }

        return new PricedCart($priced, $subtotal);
    }

    /**
     * Removed: missing or archived variant, no retail price, or a product that is hidden, not
     * publishable or in a hidden category. Unavailable: the variant is marked unavailable.
     */
    private function lineStatus(?Variant $variant): CartLineStatus
    {
        if ($variant === null || $variant->status === VariantStatus::Archived || $variant->retail_price === null) {
            return CartLineStatus::Removed;
        }

        $product = $variant->product;
        $category = $product->category;

        if (! $product->is_visible || ! $product->is_publishable || ! $category->is_visible || ($category->parent && ! $category->parent->is_visible)) {
            return CartLineStatus::Removed;
        }

        return $variant->is_available ? CartLineStatus::Ok : CartLineStatus::Unavailable;
    }

    /**
     * A category setting, falling back to the parent category when the subcategory has none.
     */
    private function categoryValue(Category $category, string $attribute): mixed
    {
        return $category->{$attribute} ?? $category->parent?->{$attribute};
    }

    /**
     * @return array{price: ?string, price_type: string, compare_at_price?: string, discount_pct?: int}
     */
    private function retailView(?string $price, ?string $compareAt): array
    {
        $view = ['price' => $price, 'price_type' => PriceType::Retail->value];

        if ($compareAt !== null && $price !== null && bccomp($compareAt, $price, 2) > 0) {
            $view['compare_at_price'] = $compareAt;
            $view['discount_pct'] = $this->discountPct($compareAt, $price);
        }

        return $view;
    }

    private function discountPct(string $compareAt, string $price): int
    {
        $pct = bcdiv(bcmul(bcsub($compareAt, $price, self::WORK_SCALE), '100', self::WORK_SCALE), $compareAt, self::WORK_SCALE);

        return (int) Money::roundHalfUp($pct, 0);
    }
}
