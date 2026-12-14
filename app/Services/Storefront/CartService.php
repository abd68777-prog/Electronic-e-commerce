<?php

namespace App\Services\Storefront;

use App\Enums\CartLineStatus;
use App\Enums\PriceType;
use App\Exceptions\ApiException;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\User;
use App\Models\Variant;
use App\Services\Pricing\PricedLine;
use App\Services\PricingService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The shopping cart: a guest cart kept in the browser and priced here (preview), and the account
 * cart kept in cart_items. Prices come from PricingService::priceLines(); an account cart flags a
 * line price_changed once when its price moved since the customer last saw it (same price type).
 */
class CartService
{
    public const MAX_QTY = 999;

    public const MAX_LINES = 50;

    public function __construct(private readonly PricingService $pricing) {}

    /**
     * A browser cart priced at retail, without writing anything. Repeated variants are added up and
     * variants that do not exist are dropped (there is no product to show).
     *
     * @param  list<array{variant_id: int|string, qty: int|string}>  $items
     * @return array<string, mixed> see self::view()
     */
    public function preview(array $items): array
    {
        $quantities = [];

        foreach ($items as $item) {
            $variantId = (int) $item['variant_id'];
            $quantities[$variantId] = min(self::MAX_QTY, ($quantities[$variantId] ?? 0) + (int) $item['qty']);
        }

        $variants = $this->variantsForDisplay(array_keys($quantities));
        $quantities = array_intersect_key($quantities, $variants->all());

        $lines = array_map(fn (int $variantId, int $qty) => ['id' => null, 'variant_id' => $variantId, 'qty' => $qty], array_keys($quantities), $quantities);

        return $this->view($lines, null, $variants);
    }

    /**
     * The account cart, newest lines first. Each ok line whose price moved since the last response
     * (same price type) is shown once as price_changed; the price seen is then saved.
     *
     * @return array<string, mixed> see self::view()
     */
    public function show(User $user): array
    {
        $view = $this->current($user);
        $this->rememberSeenPrices($view);

        return $view;
    }

    /**
     * The account cart priced now, with price_changed lines flagged, without saving the prices seen
     * (checkout decides when to: see rememberSeenPrices()).
     *
     * @return array<string, mixed> see self::view()
     */
    public function current(User $user): array
    {
        $items = CartItem::query()
            ->whereHas('cart', fn ($cart) => $cart->where('user_id', $user->id))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        return $this->view(
            $items->map(fn (CartItem $item) => ['id' => $item->id, 'variant_id' => $item->variant_id, 'qty' => $item->qty])->all(),
            $user,
            $this->variantsForDisplay($items->pluck('variant_id')->all()),
            $items->keyBy('id'),
        );
    }

    /**
     * Saves the price and price type of every ok line of a current() view as the ones last seen.
     *
     * @param  array<string, mixed>  $view
     */
    public function rememberSeenPrices(array $view): void
    {
        $lines = array_filter($view['lines'], fn (array $line) => $line['id'] !== null && $line['priced']->status === CartLineStatus::Ok);
        $items = CartItem::query()->whereKey(array_column($lines, 'id'))->get()->keyBy('id');

        foreach ($lines as $line) {
            $priced = $line['priced'];
            $item = $items->get($line['id']);

            if ($item !== null && ($item->last_seen_unit_price !== $priced->unitPrice || $item->last_seen_price_type !== $priced->priceType)) {
                $item->update(['last_seen_unit_price' => $priced->unitPrice, 'last_seen_price_type' => $priced->priceType]);
            }
        }
    }

    /**
     * Adds a variant, or adds to its quantity (999 at most).
     *
     * @return array<string, mixed>
     */
    public function add(User $user, int $variantId, int $qty): array
    {
        // Priced at the quantity the cart will hold, so the stock check (REQ12) sees the whole line.
        $inCart = (int) CartItem::query()->whereHas('cart', fn ($cart) => $cart->where('user_id', $user->id))->where('variant_id', $variantId)->value('qty');
        $priced = $this->pricing->priceLines($user, [['variant_id' => $variantId, 'qty' => min(self::MAX_QTY, $inCart + $qty)]])->lines[0];

        if ($priced->status !== CartLineStatus::Ok) {
            throw ApiException::make('ITEM_UNAVAILABLE', 409, ['lines' => [['variant_id' => $variantId, 'status' => $priced->status->value]]]);
        }

        DB::transaction(function () use ($user, $variantId, $qty, $priced): void {
            $cart = $this->lockedCart($user);
            $item = $cart->items()->where('variant_id', $variantId)->first();

            if ($item !== null) {
                $item->update(['qty' => min(self::MAX_QTY, $item->qty + $qty)]);

                return;
            }

            if ($cart->items()->count() >= self::MAX_LINES) {
                throw ValidationException::withMessages(['variant_id' => __('catalog.cart_full', ['max' => self::MAX_LINES])]);
            }

            $this->createItem($cart, $variantId, $qty, $priced);
        });

        return $this->show($user);
    }

    /**
     * A quantity above what the variant has left is 409 ITEM_UNAVAILABLE with not_enough_stock (REQ12).
     *
     * @return array<string, mixed>
     */
    public function updateQty(User $user, int $itemId, int $qty): array
    {
        $item = $this->ownItem($user, $itemId);
        $priced = $this->pricing->priceLines($user, [['variant_id' => $item->variant_id, 'qty' => $qty]])->lines[0];

        if ($priced->status === CartLineStatus::NotEnoughStock) {
            throw ApiException::make('ITEM_UNAVAILABLE', 409, ['lines' => [['variant_id' => $item->variant_id, 'status' => $priced->status->value]]]);
        }

        $item->update(['qty' => $qty]);

        return $this->show($user);
    }

    /**
     * @return array<string, mixed>
     */
    public function remove(User $user, int $itemId): array
    {
        $this->ownItem($user, $itemId)->delete();

        return $this->show($user);
    }

    /**
     * Deletes every unavailable or removed line. A line with not enough stock stays: lowering its
     * quantity fixes it.
     *
     * @return array<string, mixed>
     */
    public function removeUnavailable(User $user): array
    {
        $items = CartItem::query()->whereHas('cart', fn ($cart) => $cart->where('user_id', $user->id))->get();
        $priced = $this->pricing->priceLines($user, $items->map(fn (CartItem $item) => ['variant_id' => $item->variant_id, 'qty' => $item->qty]));

        $blocked = $items->values()->filter(fn (CartItem $item, int $index) => ! in_array($priced->lines[$index]->status, [CartLineStatus::Ok, CartLineStatus::NotEnoughStock], true));
        CartItem::query()->whereKey($blocked->modelKeys())->delete();

        return $this->show($user);
    }

    /**
     * Merges the browser cart after sign-in: a variant already in the account cart keeps the larger
     * quantity, a new one is added while the cart has room. Missing, archived and unavailable
     * variants, and lines past the limit, are ignored without an error.
     *
     * @param  list<array{variant_id: int|string, qty: int|string}>  $items
     * @return array<string, mixed>
     */
    public function merge(User $user, array $items): array
    {
        $quantities = [];

        foreach ($items as $item) {
            $variantId = (int) $item['variant_id'];
            $quantities[$variantId] = max($quantities[$variantId] ?? 0, min(self::MAX_QTY, (int) $item['qty']));
        }

        if ($quantities !== []) {
            $priced = $this->pricing->priceLines($user, array_map(
                fn (int $variantId, int $qty) => ['variant_id' => $variantId, 'qty' => $qty],
                array_keys($quantities),
                $quantities,
            ));

            DB::transaction(function () use ($user, $priced): void {
                $cart = $this->lockedCart($user);
                $existing = $cart->items()->get()->keyBy('variant_id');
                $count = $existing->count();

                foreach ($priced->lines as $line) {
                    if ($line->status !== CartLineStatus::Ok) {
                        continue;
                    }

                    if ($item = $existing->get($line->variantId)) {
                        if ($line->qty > $item->qty) {
                            $item->update(['qty' => $line->qty]);
                        }
                    } elseif ($count < self::MAX_LINES) {
                        $this->createItem($cart, $line->variantId, $line->qty, $line);
                        $count++;
                    }
                }
            });
        }

        return $this->show($user);
    }

    /**
     * Prices lines and shapes the cart: each line with its variant (for display), its PricedLine,
     * its shown status and the previous price of a price_changed line.
     *
     * @param  list<array{id: ?int, variant_id: int, qty: int}>  $lines
     * @param  Collection<int, Variant>  $variants  keyed by id
     * @param  \Illuminate\Support\Collection<int, CartItem>|null  $items  account cart items keyed by id
     * @return array{
     *     lines: list<array{id: ?int, variant: Variant, priced: PricedLine, status: CartLineStatus, previous_unit_price: ?string, compare_at_price: ?string}>,
     *     subtotal: string,
     *     item_count: int,
     *     has_blocking_lines: bool
     * }
     */
    private function view(array $lines, ?User $user, Collection $variants, ?\Illuminate\Support\Collection $items = null): array
    {
        $priced = $this->pricing->priceLines($user, $lines);
        $view = [];

        foreach ($lines as $index => $line) {
            $pricedLine = $priced->lines[$index];
            $status = $pricedLine->status;
            $previous = null;
            $item = $line['id'] !== null ? $items?->get($line['id']) : null;

            if ($status === CartLineStatus::Ok && $item?->last_seen_unit_price !== null
                && $item->last_seen_price_type === $pricedLine->priceType
                && bccomp($item->last_seen_unit_price, $pricedLine->unitPrice, 2) !== 0) {
                $status = CartLineStatus::PriceChanged;
                $previous = $item->last_seen_unit_price;
            }

            $variant = $variants->get($line['variant_id']);
            $compareAt = $pricedLine->status === CartLineStatus::Ok && $pricedLine->priceType === PriceType::Retail
                ? ($this->pricing->priceForVariant($variant, false)['compare_at_price'] ?? null)
                : null;

            $view[] = [
                'id' => $line['id'],
                'variant' => $variant,
                'priced' => $pricedLine,
                'status' => $status,
                'previous_unit_price' => $previous,
                'compare_at_price' => $compareAt,
            ];
        }

        return [
            'lines' => $view,
            'subtotal' => $priced->subtotal,
            'item_count' => array_sum(array_column($lines, 'qty')),
            'has_blocking_lines' => collect($priced->lines)->contains(fn (PricedLine $line) => ! $line->countsTowardTotal()),
        ];
    }

    /**
     * @param  list<int>  $ids
     * @return Collection<int, Variant>
     */
    private function variantsForDisplay(array $ids): Collection
    {
        return Variant::query()
            ->with([
                'values',
                'product.images' => fn ($images) => $images->processed(),
                'product.optionTypes',
            ])
            ->whereKey($ids)
            ->get()
            ->keyBy('id');
    }

    private function lockedCart(User $user): Cart
    {
        Cart::query()->firstOrCreate(['user_id' => $user->id]);

        return Cart::query()->where('user_id', $user->id)->lockForUpdate()->firstOrFail();
    }

    private function createItem(Cart $cart, int $variantId, int $qty, PricedLine $priced): void
    {
        $cart->items()->create([
            'variant_id' => $variantId,
            'qty' => $qty,
            'last_seen_unit_price' => $priced->unitPrice,
            'last_seen_price_type' => $priced->priceType,
        ]);
    }

    private function ownItem(User $user, int $itemId): CartItem
    {
        return CartItem::query()
            ->whereKey($itemId)
            ->whereHas('cart', fn ($cart) => $cart->where('user_id', $user->id))
            ->first() ?? throw ApiException::make('NOT_FOUND', 404);
    }
}
