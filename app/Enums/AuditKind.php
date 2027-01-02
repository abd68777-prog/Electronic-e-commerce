<?php

namespace App\Enums;

/**
 * What an audited action did, for the audit screen's filter and colours (REQ13). Every action of the
 * panel is listed here once; AuditLogTest fails when one is missing.
 */
enum AuditKind: string
{
    case Create = 'create';
    case Update = 'update';
    case Status = 'status';
    case Remove = 'remove';
    case Access = 'access';

    private const ACTIONS = [
        'create' => [
            'product.created', 'product.duplicated', 'product.images_uploaded', 'category.created', 'brand.created',
            'option_type.created', 'option_value.created', 'coupon.created', 'banner.created', 'testimonial.created', 'district.created',
            'staff.invited', 'account.owner_created', 'order.note_added',
        ],
        'update' => [
            'product.updated', 'product.options_updated', 'product_image.updated', 'product_image.sorted', 'variant.updated',
            'price.updated', 'price.category_updated', 'category.updated', 'category.sorted', 'brand.updated', 'brand.sorted',
            'option_type.updated', 'option_type.sorted', 'option_value.updated', 'option_value.sorted', 'coupon.updated',
            'banner.updated', 'banner.sorted', 'testimonial.updated', 'testimonial.sorted', 'page.updated', 'governorate.updated', 'district.updated', 'district.sorted',
            'district.merged', 'district.text_restored', 'customer.email_changed', 'product_request.updated', 'staff.updated', 'staff.email_changed',
            'staff.invite_resent', 'staff.invite_link_copied', 'account.password_changed', 'account.password_reset_by_server',
            'settings.store_updated', 'settings.payments_updated', 'settings.shamcash_updated',
            'settings.announcement_updated',
            'settings.exchange_rate_updated', 'settings.exchange_rate_refreshed',
        ],
        'status' => [
            'order.confirm', 'order.advance', 'order.revert', 'order.fraud_removed', 'product.visibility_changed',
            'variant.availability_changed', 'trader.approved', 'trader.reactivated', 'trader.converted', 'staff.enabled',
            'customer.unblocked',
        ],
        'remove' => [
            'product.deleted', 'product_image.deleted', 'category.deleted', 'brand.deleted', 'option_type.deleted',
            'option_value.deleted', 'coupon.deleted', 'banner.deleted', 'testimonial.deleted', 'district.deleted', 'district.text_ignored', 'product_request.deleted',
            'order.cancel', 'order.reject_receipt', 'trader.rejected', 'trader.suspended', 'customer.blocked',
            'staff.disabled', 'staff.invite_cancelled',
        ],
        'access' => ['access.denied'],
    ];

    /**
     * @return list<string>
     */
    public function actions(): array
    {
        return self::ACTIONS[$this->value];
    }

    public static function of(string $action): ?self
    {
        foreach (self::cases() as $kind) {
            if (in_array($action, $kind->actions(), true)) {
                return $kind;
            }
        }

        return null;
    }
}
