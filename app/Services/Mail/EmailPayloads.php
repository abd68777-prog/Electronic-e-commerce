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
 * ("1,250.00 $"), times in Damascus. Nothing here names a staff member, and an order shows only
 * the prices its customer paid.
 */
class EmailPayloads
{
    public function __construct(
        private readonly EmailLinks $links,
        private readonly SettingsService $settings,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function order(Order $order, string $locale): array
    {
        $order->loadMissing('items');
        $english = $locale === 'en';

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
                ])->values()->all(),
                ...$this->money('subtotal', $order->subtotal),
                ...$this->money('discount_total', $order->discount_total),
                ...$this->deliveryFee($order),
                ...$this->money('total', $order->total),
                ...$this->pounds($order, $locale),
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
     * The total in pounds at the order's rate (nulls when it has none).
     *
     * @return array{total_syp: ?string, total_syp_display: ?string, exchange_rate: ?string}
     */
    private function pounds(Order $order, string $locale): array
    {
        $totalSyp = app(ExchangeRateService::class)->orderTotals($order)['total_syp'];

        return [
            'total_syp' => $totalSyp,
            'total_syp_display' => $totalSyp === null ? null : Money::displaySyp($totalSyp, $locale),
            'exchange_rate' => $order->exchange_rate,
        ];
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
