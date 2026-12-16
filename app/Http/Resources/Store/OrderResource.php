<?php

namespace App\Http\Resources\Store;

use App\Enums\OrderStatus;
use App\Http\Resources\Concerns\LocalizedName;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatusHistory;
use App\Models\PaymentReceipt;
use App\Services\ExchangeRateService;
use App\Services\Orders\OrderStateMachine;
use App\Support\ImageUrls;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Order, for its customer. Everything comes from the order's own copy, never from the products as
 * they are now. The timeline carries no actor or staff names (م 5.5), and a reason only for a
 * rejected receipt or a cancellation; receipts carry no file links. Pound amounts use the order's
 * exchange_rate (null on an order placed before any rate was set).
 *
 * @mixin Order
 */
class OrderResource extends JsonResource
{
    use LocalizedName;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $this->resource->loadMissing(['items', 'receipts', 'statusHistory']);
        $rates = app(ExchangeRateService::class);
        $rate = $this->exchange_rate;

        return [
            'number' => $this->number,
            'type' => $this->type->value,
            'status' => $this->status->value,
            'payment_method' => $this->payment_method->value,
            'submitted_at' => $this->submitted_at->toIso8601ZuluString(),
            'customer' => [
                'name' => $this->customer_name,
                'phone' => $this->customer_phone,
                'email' => $this->customer_email,
            ],
            'delivery' => [
                'governorate_id' => $this->governorate_id,
                'governorate_name' => $this->governorate_name,
                'district_name' => $this->district_name,
                'district_other' => $this->district_other,
                'address_line' => $this->address_line,
                'lat' => (float) $this->lat,
                'lng' => (float) $this->lng,
                'preferred_place' => $this->preferred_place,
                'notes' => $this->notes,
            ],
            'items' => $this->items->map(fn (OrderItem $item) => [
                'product_id' => $item->product_id,
                'product_slug' => $item->product_slug,
                'product_name' => $this->localized($item->product_name_ar, $item->product_name_en),
                'variant_label' => $this->localized($item->variant_label_ar, $item->variant_label_en),
                'image' => $item->image_path !== null ? ImageUrls::fromBase($item->image_path) : null,
                'price_type' => $item->price_type->value,
                'unit_price' => $item->unit_price,
                'unit_price_syp' => $rates->toSypAt($item->unit_price, $rate),
                'qty' => $item->qty,
                'line_total' => $item->line_total,
                'line_total_syp' => $rates->toSypAt($item->line_total, $rate),
            ])->all(),
            'subtotal' => $this->subtotal,
            'coupon' => $this->coupon_code === null ? null : ['code' => $this->coupon_code, ...$this->couponTerms()],
            'discount_total' => $this->discount_total,
            'delivery_fee' => $this->delivery_fee,
            'total' => $this->total,
            ...$rates->orderTotals($this->resource),
            'exchange_rate' => $rate,
            'receipts' => $this->receipts->sortBy('id')->values()->map(fn (PaymentReceipt $receipt) => [
                'id' => $receipt->id,
                'status' => $receipt->status->value,
                'reject_reason' => $receipt->reject_reason,
                'created_at' => $receipt->created_at?->toIso8601ZuluString(),
                'reviewed_at' => $receipt->reviewed_at?->toIso8601ZuluString(),
            ])->all(),
            'timeline' => $this->statusHistory->map(fn (OrderStatusHistory $entry) => [
                'from_status' => $entry->from_status?->value,
                'to_status' => $entry->to_status->value,
                'reason' => in_array($entry->to_status, [OrderStatus::ReceiptRejected, OrderStatus::Cancelled], true) ? $entry->reason : null,
                'at' => $entry->created_at?->toIso8601ZuluString(),
            ])->all(),
            'cancel_reason' => $this->cancel_reason,
            'cancelled_by' => $this->cancelled_by,
            'refund_notice' => OrderStateMachine::needsRefundNotice($this->resource),
            'can_cancel' => in_array($this->status, OrderStateMachine::CUSTOMER_CANCELLABLE, true),
            'can_upload_receipt' => $this->status === OrderStatus::ReceiptRejected,
        ];
    }
}
