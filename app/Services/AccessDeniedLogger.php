<?php

namespace App\Services;

use App\Auth\Abilities;
use App\Enums\AuditType;
use App\Models\User;
use Illuminate\Support\Facades\Cache;

/**
 * Writes access.denied (REQ14): a staff account refused somewhere only the owner (or another
 * ability) may go. Two ways in, one row: an admin route that answered 403 for a missing ability
 * (bootstrap/app.php), and the panel's "owner only" page (POST /admin/audit-logs/access-denied).
 * The same account and ability is logged once every DEDUPE_MINUTES, so a page that calls the
 * API and also reports itself, or a refresh, does not flood the log. No request body is kept.
 */
class AccessDeniedLogger
{
    public const ACTION = 'access.denied';

    public const DEDUPE_MINUTES = 10;

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  string|null  $ability  The ability missing, when known
     * @param  string|null  $route  The admin route's name, for a refused API call
     * @param  string|null  $path  The panel page, when the panel reports it
     */
    public function record(User $user, ?string $ability, ?string $route = null, ?string $path = null): void
    {
        if (! $user->isAdminUser() || ($ability !== null && Abilities::has($user, $ability))) {
            return;
        }

        $key = 'access-denied:'.$user->id.':'.($ability ?? $route ?? $path ?? '-');

        if (! Cache::add($key, true, now()->addMinutes(self::DEDUPE_MINUTES))) {
            return;
        }

        $this->audit->log(AuditType::Staff, self::ACTION, 'staff', null, array_filter([
            'ability' => $ability,
            'route' => $route,
            'path' => $path,
        ], fn (?string $value) => $value !== null), $user->id);
    }
}
