<?php

namespace App\Services\Mail;

use App\Enums\EmailEvent;
use App\Enums\EmailStatus;
use App\Mail\TransactionalEmail;
use App\Models\EmailLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * The one way to send a transactional email: writes its email_logs row (queued) and queues a
 * TransactionalEmail after the commit, so a rolled-back transaction sends nothing. A blocked user
 * only gets order emails. A failure here never fails the operation that asked for the email.
 */
class MailService
{
    public function __construct(private readonly EmailPayloads $payloads) {}

    /**
     * @param  array<string, mixed>  $data  The event's data; the recipient and store are added.
     */
    public function send(EmailEvent $event, User $recipient, array $data, ?Model $subject = null): ?EmailLog
    {
        if ($recipient->isBlocked() && ! $event->isAboutOrder()) {
            return null;
        }

        try {
            $locale = $recipient->preferredLocale();
            $log = EmailLog::query()->create([
                'user_id' => $recipient->id,
                'to_email' => $recipient->email,
                'type' => $event->value,
                'subject_type' => $subject ? $subject->getTable() : null,
                'subject_id' => $subject?->getKey(),
                'locale' => $locale,
                'status' => EmailStatus::Queued,
            ]);

            $mail = new TransactionalEmail($event, $locale, [
                'recipient' => ['name' => $recipient->name, 'email' => $recipient->email],
                'store' => $this->payloads->store($locale),
                ...$data,
            ], $log->id);

            DB::afterCommit(function () use ($recipient, $mail): void {
                try {
                    Mail::to($recipient->email, $recipient->name)->queue($mail);
                } catch (Throwable $e) {
                    report($e);
                }
            });

            return $log;
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }
}
