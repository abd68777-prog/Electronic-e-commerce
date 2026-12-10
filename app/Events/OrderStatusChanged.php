<?php

namespace App\Events;

use App\Enums\ActorType;
use App\Enums\OrderStatus;
use App\Models\Order;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * One order transition, dispatched once its transaction commits. The status email (T27) and the
 * panel notifications (T26: order.receipt_uploaded, order.cancelled_by_customer) listen to it.
 */
class OrderStatusChanged implements ShouldDispatchAfterCommit
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly Order $order,
        public readonly OrderStatus $from,
        public readonly OrderStatus $to,
        public readonly ActorType $actorType,
        public readonly ?string $reason = null,
        /** A step taken back by the owner (revert): no email, no notification. */
        public readonly bool $reverted = false,
    ) {}
}
