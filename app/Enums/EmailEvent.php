<?php

namespace App\Enums;

/**
 * The fifteen transactional emails (T27). The frontend renders each one from its data.
 */
enum EmailEvent: string
{
    case OrderPlaced = 'order.placed';
    case OrderReceiptRejected = 'order.receipt_rejected';
    case OrderConfirmed = 'order.confirmed';
    case OrderPreparing = 'order.preparing';
    case OrderOutForDelivery = 'order.out_for_delivery';
    case OrderDelivered = 'order.delivered';
    case OrderCancelledByAdmin = 'order.cancelled_by_admin';
    case OrderCancelledByCustomer = 'order.cancelled_by_customer';
    case TraderApplicationReceived = 'trader.application_received';
    case TraderApproved = 'trader.approved';
    case TraderRejected = 'trader.rejected';
    case TraderSuspended = 'trader.suspended';
    case TraderReactivated = 'trader.reactivated';
    case StaffInvite = 'staff.invite';
    case PasswordReset = 'password.reset';

    /**
     * Order emails still reach a blocked customer: they are about an order already placed.
     */
    public function isAboutOrder(): bool
    {
        return str_starts_with($this->value, 'order.');
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
