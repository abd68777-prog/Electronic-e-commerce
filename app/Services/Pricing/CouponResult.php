<?php

namespace App\Services\Pricing;

use App\Models\Coupon;

/**
 * The result of CouponService::evaluate(): the coupon, its percentage, the cart lines it applies
 * to (identified by variant id) and the rounded discount.
 */
final readonly class CouponResult
{
    /**
     * @param  list<int>  $eligibleVariantIds
     */
    public function __construct(
        public Coupon $coupon,
        public string $pct,
        public array $eligibleVariantIds,
        public string $discountTotal,
    ) {}
}
