<?php

namespace App\Support;

use App\Services\PricingService;
use Illuminate\Http\Request;

/**
 * Whether the viewer of a public store request is an approved trader, decided once per request
 * (kept in the request attributes) so a page of cards does not ask the database for each card.
 */
final class StoreViewer
{
    private const ATTRIBUTE = 'store_viewer.approved_trader';

    public static function isApprovedTrader(?Request $request = null): bool
    {
        $request ??= request();

        if (! $request->attributes->has(self::ATTRIBUTE)) {
            $request->attributes->set(self::ATTRIBUTE, app(PricingService::class)->isApprovedTrader($request->user()));
        }

        return (bool) $request->attributes->get(self::ATTRIBUTE);
    }
}
