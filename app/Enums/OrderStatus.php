<?php

namespace App\Enums;

enum OrderStatus: string
{
    case PendingReceiptReview = 'PENDING_RECEIPT_REVIEW';
    case ReceiptRejected = 'RECEIPT_REJECTED';
    case PendingConfirmation = 'PENDING_CONFIRMATION';
    case Confirmed = 'CONFIRMED';
    case Preparing = 'PREPARING';
    case OutForDelivery = 'OUT_FOR_DELIVERY';
    case Delivered = 'DELIVERED';
    case Cancelled = 'CANCELLED';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
