<?php

namespace App\Listeners;

use App\Enums\ActorType;
use App\Enums\OrderStatus;
use App\Events\OrderPlaced;
use App\Events\OrderStatusChanged;
use App\Events\TraderApplied;
use App\Models\Order;
use App\Services\NotificationService;

/**
 * Turns store events into panel notifications. The events dispatch after the commit, so a
 * notification never points at something rolled back. A ShamCash order placed with its receipt
 * only gives order.created.
 */
class CreateAdminNotification
{
    public function __construct(private readonly NotificationService $notifications) {}

    public function handleOrderPlaced(OrderPlaced $event): void
    {
        $this->forOrder('order.created', $event->order);
    }

    public function handleOrderStatusChanged(OrderStatusChanged $event): void
    {
        $type = match (true) {
            $event->from === OrderStatus::ReceiptRejected && $event->to === OrderStatus::PendingReceiptReview => 'order.receipt_uploaded',
            $event->to === OrderStatus::Cancelled && $event->actorType === ActorType::Customer => 'order.cancelled_by_customer',
            default => null,
        };

        if ($type !== null) {
            $this->forOrder($type, $event->order);
        }
    }

    public function handleTraderApplied(TraderApplied $event): void
    {
        $profile = $event->profile;

        // subject_id is the user id, as in /admin/traders/{id}.
        $this->notifications->notify($event->reapply ? 'trader.reapplied' : 'trader.applied', 'trader', $profile->user_id, [
            'shop_name' => $profile->shop_name,
            'customer_name' => $profile->user?->name,
        ]);
    }

    private function forOrder(string $type, Order $order): void
    {
        $this->notifications->notify($type, 'order', $order->id, [
            'number' => $order->number,
            'customer_name' => $order->customer_name,
            'total' => $order->total,
        ]);
    }
}
