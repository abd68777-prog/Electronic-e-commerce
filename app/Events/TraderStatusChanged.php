<?php

namespace App\Events;

use App\Enums\TraderStatus;
use App\Models\TraderProfile;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A panel decision on a trader account (approved, rejected, suspended, reactivated, converted by
 * hand), dispatched after the commit. The trader emails (T27) listen to it.
 */
class TraderStatusChanged implements ShouldDispatchAfterCommit
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly TraderProfile $profile,
        public readonly ?TraderStatus $from,
        public readonly TraderStatus $to,
        public readonly ?string $reason = null,
    ) {}
}
