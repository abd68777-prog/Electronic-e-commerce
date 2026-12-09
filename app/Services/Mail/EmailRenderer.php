<?php

namespace App\Services\Mail;

use App\Enums\EmailEvent;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Asks the frontend for an email's subject and HTML (x-email-render in the contract). The body is
 * signed with HMAC-SHA256 so the frontend can tell the API asked. Any failure throws, and the
 * queued email retries.
 */
class EmailRenderer
{
    /**
     * @param  array<string, mixed>  $data
     * @return array{subject: string, html: string, text: ?string}
     */
    public function render(EmailEvent $event, string $locale, array $data): array
    {
        $url = config('smartlife.mail_render.url');
        $secret = (string) config('smartlife.mail_render.secret');

        if (blank($url) || $secret === '') {
            throw new RuntimeException('MAIL_RENDER_URL and MAIL_RENDER_SECRET must be set to send emails.');
        }

        $body = json_encode(['event' => $event->value, 'locale' => $locale, 'data' => $data], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $response = Http::timeout((int) config('smartlife.mail_render.timeout', 10))
            ->acceptJson()
            ->withHeaders(['X-Signature' => self::sign($body, $secret)])
            ->withBody($body, 'application/json')
            ->post($url)
            ->throw();

        $subject = $response->json('subject');
        $html = $response->json('html');

        if (! is_string($subject) || $subject === '' || ! is_string($html) || $html === '') {
            throw new RuntimeException("The frontend returned no subject or html for {$event->value}.");
        }

        $text = $response->json('text');

        return ['subject' => $subject, 'html' => $html, 'text' => is_string($text) && $text !== '' ? $text : null];
    }

    public static function sign(string $body, string $secret): string
    {
        return hash_hmac('sha256', $body, $secret);
    }
}
