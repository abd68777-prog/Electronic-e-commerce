<?php

namespace App\Events;

use App\Models\TraderProfile;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A trader application was submitted (on signup, an upgrade, or a re-application after a
 * rejection). Listeners notify the owner and email the trader; dispatched after the commit.
 */
class TraderApplied implements ShouldDispatchAfterCommit
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public TraderProfile $profile,
        public bool $reapply = false,
    ) {}
}
