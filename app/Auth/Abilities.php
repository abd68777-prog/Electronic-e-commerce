<?php

namespace App\Auth;

use App\Enums\UserType;
use App\Models\User;

/**
 * The fixed admin abilities matrix: the owner has every ability, staff a fixed subset.
 * Each ability is also a Gate (see AppServiceProvider), used by routes as `can:<ability>`.
 */
final class Abilities
{
    public const ORDERS_MANAGE = 'orders.manage';

    /** Taking an order back one delivery step after a mistaken advance: the owner only. */
    public const ORDERS_REVERT = 'orders.revert';

    public const DASHBOARD_SALES = 'dashboard.sales';

    public const PRODUCTS_MANAGE = 'products.manage';

    public const PRICES_MANAGE = 'prices.manage';

    public const CATALOG_MANAGE = 'catalog.manage';

    /** Deleting products, categories, brands, option types and values: the owner only (T18R). */
    public const CATALOG_DELETE = 'catalog.delete';

    public const CUSTOMERS_VIEW = 'customers.view';

    public const CUSTOMERS_BLOCK = 'customers.block';

    public const TRADERS_MANAGE = 'traders.manage';

    public const COUPONS_MANAGE = 'coupons.manage';

    public const LOCATIONS_MANAGE = 'locations.manage';

    public const CONTENT_MANAGE = 'content.manage';

    public const SETTINGS_MANAGE = 'settings.manage';

    public const STAFF_MANAGE = 'staff.manage';

    public const AUDIT_VIEW = 'audit.view';

    /** Every ability, in the contract's order. */
    public const ALL = [
        self::ORDERS_MANAGE,
        self::ORDERS_REVERT,
        self::DASHBOARD_SALES,
        self::PRODUCTS_MANAGE,
        self::PRICES_MANAGE,
        self::CATALOG_MANAGE,
        self::CATALOG_DELETE,
        self::CUSTOMERS_VIEW,
        self::CUSTOMERS_BLOCK,
        self::TRADERS_MANAGE,
        self::COUPONS_MANAGE,
        self::LOCATIONS_MANAGE,
        self::CONTENT_MANAGE,
        self::SETTINGS_MANAGE,
        self::STAFF_MANAGE,
        self::AUDIT_VIEW,
    ];

    public const STAFF = [
        self::ORDERS_MANAGE,
        self::PRODUCTS_MANAGE,
        self::CATALOG_MANAGE,
        self::CUSTOMERS_VIEW,
        self::LOCATIONS_MANAGE,
        self::CONTENT_MANAGE,
    ];

    /**
     * @return list<string>
     */
    public static function for(User $user): array
    {
        return match ($user->type) {
            UserType::Owner => self::ALL,
            UserType::Staff => self::STAFF,
            default => [],
        };
    }

    public static function has(User $user, string $ability): bool
    {
        return in_array($ability, self::for($user), true);
    }
}
