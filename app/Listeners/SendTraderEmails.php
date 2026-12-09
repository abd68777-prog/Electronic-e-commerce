<?php

namespace App\Listeners;

use App\Enums\EmailEvent;
use App\Enums\TraderStatus;
use App\Events\TraderApplied;
use App\Events\TraderStatusChanged;
use App\Models\TraderProfile;
use App\Services\Mail\EmailPayloads;
use App\Services\Mail\MailService;

/**
 * Trader emails (9 to 13 in T27). Approving and converting by hand send trader.approved; an
 * approval from suspended is a reactivation.
 */
class SendTraderEmails
{
    public function __construct(
        private readonly MailService $mail,
        private readonly EmailPayloads $payloads,
    ) {}

    public function handleTraderApplied(TraderApplied $event): void
    {
        $this->send(EmailEvent::TraderApplicationReceived, $event->profile);
    }

    public function handleTraderStatusChanged(TraderStatusChanged $event): void
    {
        $mail = match ($event->to) {
            TraderStatus::Approved => $event->from === TraderStatus::Suspended ? EmailEvent::TraderReactivated : EmailEvent::TraderApproved,
            TraderStatus::Rejected => EmailEvent::TraderRejected,
            TraderStatus::Suspended => EmailEvent::TraderSuspended,
            default => null,
        };

        if ($mail !== null) {
            $this->send($mail, $event->profile, $event->reason);
        }
    }

    private function send(EmailEvent $mail, TraderProfile $profile, ?string $reason = null): void
    {
        $profile->loadMissing('user');

        if ($profile->user === null) {
            return;
        }

        $this->mail->send($mail, $profile->user, $this->payloads->trader($profile, $profile->user->preferredLocale(), $reason), $profile);
    }
}
