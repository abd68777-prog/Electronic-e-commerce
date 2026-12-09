<?php

namespace App\Mail;

use App\Enums\EmailEvent;
use App\Enums\EmailStatus;
use App\Models\EmailLog;
use App\Services\Mail\EmailRenderer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Mail\Factory;
use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Headers;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Str;
use Throwable;

/**
 * Every transactional email: the frontend renders it when the queue sends it (EmailRenderer), so a
 * failed render or SMTP error retries 3 times (1, 10 and 30 minutes apart). Queued after the
 * commit. Its email_logs row is marked sent by MarkEmailSent and failed here.
 */
class TransactionalEmail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public int $tries = 3;

    /** @var array{subject: string, html: string, text: ?string}|null */
    private ?array $rendered = null;

    /**
     * @param  array<string, mixed>  $data
     */
    public function __construct(
        public readonly EmailEvent $event,
        public readonly string $emailLocale,
        public readonly array $data,
        public readonly int $logId,
    ) {
        $this->afterCommit();
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [60, 600, 1800];
    }

    /**
     * Rendered here, when the queue really sends it, never while building or faking the mailable.
     *
     * @param  Factory|Mailer  $mailer
     */
    public function send($mailer)
    {
        $rendered = $this->rendered();
        $this->subject($rendered['subject'])->html($rendered['html']);

        return parent::send($mailer);
    }

    public function headers(): Headers
    {
        return new Headers(text: ['X-Email-Log-Id' => (string) $this->logId]);
    }

    /**
     * After the last attempt.
     */
    public function failed(Throwable $exception): void
    {
        EmailLog::query()->whereKey($this->logId)->update([
            'status' => EmailStatus::Failed,
            'error' => Str::limit($exception->getMessage(), 1000),
        ]);
    }

    /**
     * Rendered once per attempt; each attempt is counted.
     *
     * @return array{subject: string, html: string, text: ?string}
     */
    private function rendered(): array
    {
        if ($this->rendered === null) {
            EmailLog::query()->whereKey($this->logId)->increment('attempts');
            $this->rendered = app(EmailRenderer::class)->render($this->event, $this->emailLocale, $this->data);
        }

        return $this->rendered;
    }
}
