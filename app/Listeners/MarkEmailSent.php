<?php

namespace App\Listeners;

use App\Enums\EmailStatus;
use App\Models\EmailLog;
use Illuminate\Mail\Events\MessageSent;

/**
 * Marks the email_logs row of a sent TransactionalEmail (header X-Email-Log-Id).
 */
class MarkEmailSent
{
    public function handle(MessageSent $event): void
    {
        $id = $event->message->getHeaders()->get('X-Email-Log-Id')?->getBodyAsString();

        if ($id !== null && ctype_digit($id)) {
            EmailLog::query()->whereKey((int) $id)->update(['status' => EmailStatus::Sent, 'sent_at' => now(), 'error' => null]);
        }
    }
}
