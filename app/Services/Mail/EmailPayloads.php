<?php

namespace App\Services\Mail;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\TraderProfile;
use App\Services\ExchangeRateService;
use App\Services\Orders\AdminOrderService;
use App\Services\SettingsService;
use App\Support\Money;

/**
 * The data each email gives the frontend to render. Amounts come raw and for display
 * ("1,250.00 $"), each with its pounds at the order's rate ("15,600 ل.س", REQ16: the customer
 * sees only these), times in Damascus. Nothing here names a staff member or the exchange rate, and
 * an order shows only the prices its customer paid.
 */
class EmailPayloads
{
    public function __construct(
        private readonly EmailLinks $links,
        private readonly SettingsService $settings,
        private readonly ExchangeRateService $rates,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function order(Order $order, string $locale): array
    {
        $order->loadMissing('items');
        $english = $locale === 'en';
        $rate = $order->exchange_rate;
        $totals = $this->rates->orderTotals($order);

        return [
            'order' => [
                'number' => $order->number,
                'status' => $order->status->value,
                'type' => $order->type->value,
                'payment_method' => $order->payment_method->value,
                'submitted_at' => $order->submitted_at?->copy()->setTimezone(AdminOrderService::TIMEZONE)->toIso8601String(),
                'customer_name' => $order->customer_name,
                'delivery' => [
                    'governorate_name' => $order->governorate_name,
                    'district_name' => $order->district_name,
                    'address_line' => $order->address_line,
                ],
                'items' => $order->items->map(fn (OrderItem $item) => [
                    'name' => ($english ? $item->product_name_en : null) ?: $item->product_name_ar,
                    'variant' => ($english ? $item->variant_label_en : null) ?: $item->variant_label_ar,
                    'qty' => $item->qty,
                    ...$this->money('unit_price', $item->unit_price),
                    ...$this->money('line_total', $item->line_total),
                    ...$this->pounds('unit_price_syp', $this->rates->toSypAt($item->unit_price, $rate), $locale),
                    ...$this->pounds('line_total_syp', $this->rates->toSypAt($item->line_total, $rate), $locale),
                ])->values()->all(),
                ...$this->money('subtotal', $order->subtotal),
                ...$this->money('discount_total', $order->discount_total),
                ...$this->deliveryFee($order),
                ...$this->money('total', $order->total),
                ...$this->pounds('subtotal_syp', $totals['subtotal_syp'], $locale),
                ...$this->pounds('discount_total_syp', $totals['discount_total_syp'], $locale),
                ...$this->pounds('delivery_fee_syp', $totals['delivery_fee_syp'], $locale),
                ...$this->pounds('total_syp', $totals['total_syp'], $locale),
                'coupon_code' => $order->coupon_code,
            ],
            'links' => ['order' => $this->links->order($order, $locale)],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function trader(TraderProfile $profile, string $locale, ?string $reason = null): array
    {
        return [
            'trader' => ['name' => $profile->user?->name, 'shop_name' => $profile->shop_name],
            'reason' => $reason,
            'links' => ['trader_account' => $this->links->traderAccount($locale)],
        ];
    }

    /**
     * The store's contact details for the customer.
     *
     * @return array{name: ?string, phone: ?string, whatsapp: ?string}
     */
    public function store(string $locale): array
    {
        $store = (array) $this->settings->get(SettingsService::STORE, []);

        return [
            'name' => (($locale === 'en' ? ($store['name_en'] ?? null) : null) ?: ($store['name_ar'] ?? null)) ?: config('app.name'),
            'phone' => $store['phone'] ?? null,
            'whatsapp' => $store['whatsapp'] ?? null,
        ];
    }

    /**
     * Null when the governorate had no fee yet: it is agreed by phone, and not free.
     *
     * @return array{delivery_fee: ?string, delivery_fee_display: ?string}
     */
    private function deliveryFee(Order $order): array
    {
        return $order->delivery_fee === null ? ['delivery_fee' => null, 'delivery_fee_display' => null] : $this->money('delivery_fee', $order->delivery_fee);
    }

    /**
     * A pound amount and its display ("15,600 ل.س" / "15,600 SYP"); nulls for an order without a
     * rate, or a delivery fee not set.
     *
     * @return array<string, ?string>
     */
    private function pounds(string $key, ?string $syp, string $locale): array
    {
        return [$key => $syp, $key.'_display' => $syp === null ? null : Money::displaySyp($syp, $locale)];
    }

    /**
     * @return array<string, string>
     */
    private function money(string $key, mixed $amount): array
    {
        $amount = Money::format((string) ($amount ?? '0'));

        return [$key => $amount, $key.'_display' => Money::display($amount)];
    }
}
