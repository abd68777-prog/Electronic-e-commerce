<?php

namespace App\Enums;

/**
 * The audit log's type: the filter of the audit screen (T28).
 */
enum AuditType: string
{
    case Order = 'order';
    case Product = 'product';
    case Price = 'price';
    case Trader = 'trader';
    case Customer = 'customer';
    case Coupon = 'coupon';
    case Settings = 'settings';
    case Catalog = 'catalog';
    case Content = 'content';
    case Staff = 'staff';
    case Location = 'location';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
