<?php

namespace App\Services\Storefront;

use App\Enums\CartLineStatus;
use App\Enums\PaymentMethod;
use App\Exceptions\ApiException;
use App\Models\User;
use App\Services\CouponService;
use App\Services\Pricing\CouponResult;
use App\Services\Pricing\PricedCart;
use App\Services\SettingsService;
use Illuminate\Validation\ValidationException;
use Smartlife\Locations\Models\Governorate;

/**
 * The step before the order: the payment details, and the quote of the account cart with the
 * governorate, payment method and coupon. Nothing is stored but the prices the customer has seen;
 * POST /orders (T19) recomputes the quote and compares its quote_hash.
 */
class CheckoutService
{
    public function __construct(
        private readonly CartService $carts,
        private readonly CouponService $coupons,
        private readonly SettingsService $settings,
    ) {}

    /**
     * The enabled methods, and the ShamCash account only while ShamCash is enabled.
     *
     * @return array{methods: list<PaymentMethod>, shamcash: ?array<string, mixed>}
     */
    public function paymentInfo(): array
    {
        $methods = $this->settings->enabledPaymentMethods();

        return [
            'methods' => $methods,
            'shamcash' => in_array(PaymentMethod::Shamcash, $methods, true)
                ? (array) $this->settings->get(SettingsService::SHAMCASH, [])
                : null,
        ];
    }

    /**
     * Checks, in this order: a trader pending review (403 TRADER_PENDING), an empty cart (422 on
     * cart), the governorate (409 GOVERNORATE_DISABLED), the payment method (409
     * PAYMENT_METHOD_DISABLED), unavailable or removed lines (409 ITEM_UNAVAILABLE), changed prices
     * (409 PRICE_CHANGED, after saving the new prices so the next quote passes) and the coupon
     * (422 COUPON_INVALID, checked only, not reserved).
     *
     * @return array{cart: array<string, mixed>, coupon: ?CouponResult, discount_total: string, total: string, payment_method: PaymentMethod, quote_hash: string}
     */
    public function quote(User $user, int $governorateId, PaymentMethod $method, ?string $couponCode): array
    {
        if (! $user->canCheckout()) {
            throw ApiException::make('TRADER_PENDING', 403);
        }

        $cart = $this->carts->current($user);

        if ($cart['lines'] === []) {
            throw ValidationException::withMessages(['cart' => 'empty']);
        }

        if (! Governorate::query()->whereKey($governorateId)->where('delivery_enabled', true)->exists()) {
            throw ApiException::make('GOVERNORATE_DISABLED', 409);
        }

        if (! in_array($method, $this->settings->enabledPaymentMethods(), true)) {
            throw ApiException::make('PAYMENT_METHOD_DISABLED', 409);
        }

        $blocked = array_values(array_filter($cart['lines'], fn (array $line) => ! $line['priced']->countsTowardTotal()));

        if ($blocked !== []) {
            throw ApiException::make('ITEM_UNAVAILABLE', 409, ['lines' => array_map(fn (array $line) => [
                'variant_id' => $line['priced']->variantId,
                'status' => $line['priced']->status->value,
            ], $blocked)]);
        }

        $changed = array_values(array_filter($cart['lines'], fn (array $line) => $line['status'] === CartLineStatus::PriceChanged));
        $this->carts->rememberSeenPrices($cart);

        if ($changed !== []) {
            throw ApiException::make('PRICE_CHANGED', 409, ['lines' => array_map(fn (array $line) => [
                'variant_id' => $line['priced']->variantId,
                'previous_unit_price' => $line['previous_unit_price'],
                'unit_price' => $line['priced']->unitPrice,
            ], $changed)]);
        }

        $coupon = null;
        $discount = '0.00';

        if ($couponCode !== null && trim($couponCode) !== '') {
            $priced = new PricedCart(array_column($cart['lines'], 'priced'), $cart['subtotal']);
            $coupon = $this->coupons->evaluate($couponCode, $user, $priced);
            $discount = $coupon->discountTotal;
        }

        $total = bcsub($cart['subtotal'], $discount, 2);

        return [
            'cart' => $cart,
            'coupon' => $coupon,
            'discount_total' => $discount,
            'total' => $total,
            'payment_method' => $method,
            'quote_hash' => QuoteHasher::hash(
                array_map(fn (array $line) => [
                    'variant_id' => $line['priced']->variantId,
                    'qty' => $line['priced']->qty,
                    'price_type' => $line['priced']->priceType->value,
                    'unit_price' => $line['priced']->unitPrice,
                ], $cart['lines']),
                $coupon?->coupon->code,
                $discount,
                $total,
                $method->value,
            ),
        ];
    }
}
