<?php

namespace App\Enums;

/**
 * Retail: retail prices only, refused to approved traders. All: wholesale prices too, for traders.
 */
enum CouponAppliesTo: string
{
    case Retail = 'retail';
    case All = 'all';
}
