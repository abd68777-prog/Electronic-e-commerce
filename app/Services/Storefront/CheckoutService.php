<?php

namespace App\Services\Storefront;

use App\Enums\ActorType;
use App\Enums\CartLineStatus;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentMethod;
use App\Enums\PriceType;
use App\Enums\ReceiptStatus;
use App\Events\OrderPlaced;
use App\Exceptions\ApiException;
use App\Http\Resources\Store\QuoteResource;
use App\Models\CartItem;
use App\Models\Order;
use App\Models\User;
use App\Models\Variant;
use App\Services\AddressService;
use App\Services\CouponService;
use App\Services\DistrictMatcher;
use App\Services\ExchangeRateService;
use App\Services\Media\PrivateFileService;
use App\Services\Pricing\CouponResult;
use App\Services\Pricing\PricedCart;
use App\Services\SettingsService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Smartlife\Locations\Models\District;
use Smartlife\Locations\Models\Governorate;
use Throwable;

/**
 * Checkout: the payment details, the quote of the account cart (T18) and placing the order (T19).
 * The quote stores nothing but the prices the customer has seen; placeOrder() prices the cart the
 * same way and compares the quote_hash.
 */
class CheckoutService
{
    public function __construct(
        private readonly DistrictMatcher $districts,
        private readonly CartService $carts,
        private readonly CouponService $coupons,
        private readonly SettingsService $settings,
        private readonly AddressService $addresses,
        private readonly PrivateFileService $files,
        private readonly ExchangeRateService $rates,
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
     * @return array{cart: array<string, mixed>, coupon: ?CouponResult, discount_total: string, delivery_fee: ?string, delivery_days_min: ?int, delivery_days_max: ?int, total: string, exchange_rate: ?string, totals_syp: array{subtotal_syp: ?string, discount_total_syp: ?string, delivery_fee_syp: ?string, total_syp: ?string}, payment_method: PaymentMethod, quote_hash: string}
     */
    public function quote(User $user, int $governorateId, PaymentMethod $method, ?string $couponCode): array
    {
        $cart = $this->checkedCart($user, $governorateId, $method);

        $changed = array_values(array_filter($cart['lines'], fn (array $line) => $line['status'] === CartLineStatus::PriceChanged));
        $this->carts->rememberSeenPrices($cart);

        if ($changed !== []) {
            throw ApiException::make('PRICE_CHANGED', 409, ['lines' => array_map(fn (array $line) => [
                'variant_id' => $line['priced']->variantId,
                'previous_unit_price' => $line['previous_unit_price'],
                'unit_price' => $line['priced']->unitPrice,
            ], $changed)]);
        }

        return $this->price($user, $cart, $method, $couponCode, $governorateId);
    }

    /**
     * Places the order of the account cart. A key the user already used returns that order as it
     * is (created false). Otherwise: RECEIPT_REQUIRED for ShamCash without a receipt, the quote
     * checks, then PRICE_CHANGED with details.quote when the cart no longer gives the quote_hash
     * the customer confirmed. Inside one transaction the variants are locked and checked again,
     * the coupon use is reserved, and the order keeps a fixed copy of its lines and address. The
     * stored receipt is deleted when anything fails; OrderPlaced goes out after the commit.
     *
     * @param  array<string, mixed>  $data  Validated PlaceOrderRequest without the receipt
     * @return array{order: Order, created: bool}
     */
    public function placeOrder(User $user, array $data, ?UploadedFile $receipt): array
    {
        $existing = $user->orders()->where('idempotency_key', $data['idempotency_key'])->first();

        if ($existing !== null) {
            return ['order' => $existing, 'created' => false];
        }

        $method = PaymentMethod::from($data['payment_method']);

        if ($method === PaymentMethod::Shamcash && $receipt === null) {
            throw ApiException::make('RECEIPT_REQUIRED', 422);
        }

        $address = $this->deliveryAddress($user, $data);
        $couponCode = $data['coupon_code'] ?? null;
        $cart = $this->checkedCart($user, $address['governorate']->id, $method);

        $quote = $this->price($user, $cart, $method, $couponCode, $address['governorate']->id);

        if ($quote['quote_hash'] !== $data['quote_hash']) {
            $this->carts->rememberSeenPrices($cart);

            throw $this->priceChanged($quote);
        }

        $receiptPath = $receipt === null ? null : $this->files->storeReceipt($user, $receipt);

        try {
            $order = DB::transaction(function () use ($user, $data, $method, $couponCode, $address, $cart, $receiptPath): Order {
                Variant::query()->whereKey(array_map(fn (array $line) => $line['priced']->variantId, $cart['lines']))->lockForUpdate()->get();

                $cart = $this->checkedCart($user, $address['governorate']->id, $method);
                $quote = $this->price($user, $cart, $method, $couponCode, $address['governorate']->id);

                if ($quote['quote_hash'] !== $data['quote_hash']) {
                    throw $this->priceChanged($quote);
                }

                $order = $this->createOrder($user, $data, $method, $address, $quote);
                $this->createItems($order, $quote);

                if ($receiptPath !== null) {
                    $order->receipts()->create(['path' => $receiptPath, 'status' => ReceiptStatus::Pending]);
                }

                $order->statusHistory()->create(['from_status' => null, 'to_status' => $order->status, 'actor_type' => ActorType::Customer, 'actor_id' => $user->id]);

                if (($data['save_address'] ?? false) && ! isset($data['address_id'])) {
                    $this->addresses->create($user, [
                        'label' => $data['address_label'] ?? $address['governorate']->name_ar,
                        ...array_intersect_key($data, array_flip(['governorate_id', 'district_id', 'district_other', 'address_line', 'lat', 'lng'])),
                    ]);
                }

                CartItem::query()->whereHas('cart', fn ($carts) => $carts->where('user_id', $user->id))->delete();

                OrderPlaced::dispatch($order);

                return $order;
            });
        } catch (Throwable $e) {
            if ($receiptPath !== null) {
                Storage::disk('local')->delete($receiptPath);
            }

            throw $e;
        }

        return ['order' => $order, 'created' => true];
    }

    /**
     * The account cart priced now, after the checks shared by the quote and the order: a trader
     * pending review, an empty cart, the governorate, the payment method and blocking lines.
     *
     * @return array<string, mixed> see CartService::current()
     */
    private function checkedCart(User $user, int $governorateId, PaymentMethod $method): array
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

        return $cart;
    }

    /**
     * The coupon (checked, not reserved), the governorate's delivery fee, the totals and the
     * quote_hash of a checked cart.
     *
     * @param  array<string, mixed>  $cart
     * @return array{cart: array<string, mixed>, coupon: ?CouponResult, discount_total: string, delivery_fee: ?string, delivery_days_min: ?int, delivery_days_max: ?int, total: string, exchange_rate: ?string, totals_syp: array{subtotal_syp: ?string, discount_total_syp: ?string, delivery_fee_syp: ?string, total_syp: ?string}, payment_method: PaymentMethod, quote_hash: string}
     */
    private function price(User $user, array $cart, PaymentMethod $method, ?string $couponCode, int $governorateId): array
    {
        $governorate = Governorate::query()->findOrFail($governorateId);
        $coupon = null;
        $discount = '0.00';

        if ($couponCode !== null && trim($couponCode) !== '') {
            $coupon = $this->coupons->evaluate($couponCode, $user, $this->pricedCart($cart));
            $discount = $coupon->discountTotal;
        }

        // The coupon never touches the delivery fee; without a fee yet the total leaves it out.
        $goods = bcsub($cart['subtotal'], $discount, 2);
        $total = bcadd($goods, $governorate->delivery_fee ?? '0', 2);
        $rate = $this->rates->rate();
        $totals = $this->rates->totalsAt($cart['subtotal'], $goods, $governorate->delivery_fee, $rate);

        return [
            'cart' => $cart,
            'coupon' => $coupon,
            'discount_total' => $discount,
            'delivery_fee' => $governorate->delivery_fee,
            'delivery_days_min' => $governorate->delivery_days_min,
            'delivery_days_max' => $governorate->delivery_days_max,
            'total' => $total,
            'exchange_rate' => $rate,
            'totals_syp' => $totals,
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
                $governorate->delivery_fee,
                $totals['total_syp'],
            ),
        ];
    }

    /**
     * @param  array<string, mixed>  $cart
     */
    private function pricedCart(array $cart): PricedCart
    {
        return new PricedCart(array_column($cart['lines'], 'priced'), $cart['subtotal']);
    }

    /**
     * @param  array<string, mixed>  $quote
     */
    private function priceChanged(array $quote): ApiException
    {
        return ApiException::make('PRICE_CHANGED', 409, ['quote' => QuoteResource::make($quote)->resolve()]);
    }

    /**
     * The delivery address: a saved address of the user, or the fields sent.
     *
     * @param  array<string, mixed>  $data
     * @return array{governorate: Governorate, district: ?District, district_other: ?string, address_line: string, lat: string|float, lng: string|float}
     */
    private function deliveryAddress(User $user, array $data): array
    {
        if (isset($data['address_id'])) {
            $saved = $user->addresses()->with(['governorate', 'district'])->findOrFail($data['address_id']);

            return [
                'governorate' => $saved->governorate,
                'district' => $saved->district ?? $this->matchedDistrict($saved->governorate_id, $saved->district_other),
                'district_other' => $saved->district_other,
                'address_line' => $saved->address_line,
                'lat' => $saved->lat,
                'lng' => $saved->lng,
            ];
        }

        $governorate = Governorate::query()->findOrFail($data['governorate_id']);
        $district = isset($data['district_id']) ? District::query()->find($data['district_id']) : null;

        return [
            'governorate' => $governorate,
            'district' => $district ?? $this->matchedDistrict($governorate->id, $data['district_other'] ?? null),
            'district_other' => $district === null ? ($data['district_other'] ?? null) : null,
            'address_line' => $data['address_line'],
            'lat' => $data['lat'],
            'lng' => $data['lng'],
        ];
    }

    private function matchedDistrict(int $governorateId, ?string $typed): ?District
    {
        return $typed === null ? null : $this->districts->match($governorateId, $typed);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $address  see deliveryAddress()
     * @param  array<string, mixed>  $quote
     */
    private function createOrder(User $user, array $data, PaymentMethod $method, array $address, array $quote): Order
    {
        $isWholesale = collect($quote['cart']['lines'])->contains(fn (array $line) => $line['priced']->priceType === PriceType::Wholesale);

        $order = $user->orders()->create([
            'type' => $isWholesale ? OrderType::Wholesale : OrderType::Retail,
            'status' => $method === PaymentMethod::Shamcash ? OrderStatus::PendingReceiptReview : OrderStatus::PendingConfirmation,
            'payment_method' => $method,
            'customer_name' => $data['customer_name'],
            'customer_phone' => $data['customer_phone'],
            'customer_email' => $user->email,
            'governorate_id' => $address['governorate']->id,
            'governorate_name' => $address['governorate']->name_ar,
            'district_id' => $address['district']?->id,
            // A typed name stays as typed, also when it was matched to an official district.
            'district_name' => $address['district_other'] ?? $address['district']?->name_ar,
            'district_other' => $address['district'] === null && $address['district_other'] !== null,
            'address_line' => $address['address_line'],
            'preferred_place' => $data['preferred_place'] ?? null,
            'notes' => $data['notes'] ?? null,
            'lat' => $address['lat'],
            'lng' => $address['lng'],
            'subtotal' => $quote['cart']['subtotal'],
            'discount_total' => $quote['discount_total'],
            'delivery_fee' => $quote['delivery_fee'],
            'total' => $quote['total'],
            'exchange_rate' => $quote['exchange_rate'],
            'coupon_id' => $quote['coupon']?->coupon->id,
            'coupon_code' => $quote['coupon']?->coupon->code,
            'coupon_type' => $quote['coupon']?->coupon->type,
            'coupon_pct' => $quote['coupon']?->coupon->pct,
            'coupon_amount' => $quote['coupon']?->coupon->amount,
            'coupon_max_discount' => $quote['coupon']?->coupon->max_discount,
            'idempotency_key' => $data['idempotency_key'],
            'submitted_at' => now(),
        ]);

        if ($quote['coupon'] !== null) {
            $this->coupons->reserve($quote['coupon']->coupon->code, $user, $this->pricedCart($quote['cart']), $order);
        }

        return $order;
    }

    /**
     * A fixed copy of each line: names, slug, option label and image as they are now.
     *
     * @param  array<string, mixed>  $quote
     */
    private function createItems(Order $order, array $quote): void
    {
        $eligible = $quote['coupon']?->eligibleVariantIds ?? [];

        foreach ($quote['cart']['lines'] as $line) {
            /** @var Variant $variant */
            $variant = $line['variant'];
            $priced = $line['priced'];
            $product = $variant->product;

            $order->items()->create([
                'variant_id' => $variant->id,
                'product_id' => $product->id,
                'product_name_ar' => $product->name_ar,
                'product_name_en' => $product->name_en,
                'product_slug' => $product->slug,
                'variant_label_ar' => $variant->optionLabel('ar'),
                'variant_label_en' => $variant->optionLabel('en'),
                'image_path' => $variant->displayImage()?->path_base,
                'price_type' => $priced->priceType,
                'unit_price' => $priced->unitPrice,
                'qty' => $priced->qty,
                'line_total' => $priced->lineTotal,
                'coupon_eligible' => in_array($variant->id, $eligible, true),
            ]);
        }
    }
}
