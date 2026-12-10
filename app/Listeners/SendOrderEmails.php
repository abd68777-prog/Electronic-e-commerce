<?php

namespace App\Listeners;

use App\Enums\ActorType;
use App\Enums\EmailEvent;
use App\Enums\OrderStatus;
use App\Events\OrderPlaced;
use App\Events\OrderStatusChanged;
use App\Models\Order;
use App\Services\Mail\EmailLinks;
use App\Services\Mail\EmailPayloads;
use App\Services\Mail\MailService;
use App\Services\Orders\OrderStateMachine;

/**
 * The customer's order emails (1 to 8 in T27). A skipped delivery step sends only the email of
 * the status reached.
 */
class SendOrderEmails
{
    public function __construct(
        private readonly MailService $mail,
        private readonly EmailPayloads $payloads,
        private readonly EmailLinks $links,
    ) {}

    public function handleOrderPlaced(OrderPlaced $event): void
    {
        $this->send(EmailEvent::OrderPlaced, $event->order);
    }

    public function handleOrderStatusChanged(OrderStatusChanged $event): void
    {
        // Taking a step back corrects the panel; the customer is not emailed about it.
        if ($event->reverted) {
            return;
        }

        $mail = match ($event->to) {
            OrderStatus::ReceiptRejected => EmailEvent::OrderReceiptRejected,
            OrderStatus::Confirmed => EmailEvent::OrderConfirmed,
            OrderStatus::Preparing => EmailEvent::OrderPreparing,
            OrderStatus::OutForDelivery => EmailEvent::OrderOutForDelivery,
            OrderStatus::Delivered => EmailEvent::OrderDelivered,
            OrderStatus::Cancelled => $event->actorType === ActorType::Customer ? EmailEvent::OrderCancelledByCustomer : EmailEvent::OrderCancelledByAdmin,
            default => null,
        };

        if ($mail !== null) {
            $this->send($mail, $event->order, $event->reason);
        }
    }

    private function send(EmailEvent $mail, Order $order, ?string $reason = null): void
    {
        $order->loadMissing(['user', 'items', 'receipts']);
        $customer = $order->user;

        if ($customer === null) {
            return;
        }

        $locale = $customer->preferredLocale();
        $data = $this->payloads->order($order, $locale);

        match ($mail) {
            EmailEvent::OrderReceiptRejected, EmailEvent::OrderCancelledByCustomer => $data['reason'] = $reason,
            EmailEvent::OrderDelivered => $data['links']['warranty'] = $this->links->warranty($locale),
            EmailEvent::OrderCancelledByAdmin => $data += ['reason' => $reason, 'refund_notice' => OrderStateMachine::needsRefundNotice($order)],
            default => null,
        };

        $this->mail->send($mail, $customer, $data, $order);
    }
}
