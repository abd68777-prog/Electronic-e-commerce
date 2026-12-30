<?php

namespace App\Services;

use App\Support\LocalTime;
use Illuminate\Support\Carbon;

/**
 * The announcement bar at the top of the store (REQ20): its defaults, what the store shows of it
 * now, and when its dates turn it on or off. SettingsAdminService saves it.
 */
class AnnouncementService
{
    /** What a field is before it is saved, and when a save leaves it out. */
    public const DEFAULTS = [
        'is_active' => false,
        'messages' => [
            ['link' => null, 'text_ar' => 'احصل على توصيل 5 منتجات بنفس تكلفة توصيل منتج واحد فقط! ضمن فاتورة واحدة!', 'text_en' => null],
        ],
        'badge_visible' => true,
        'badge_ar' => 'عروض حصرية',
        'badge_en' => 'Exclusive offers',
        'background_color' => '#0167A0',
        'text_color' => '#FFFFFF',
        'speed' => 24,
        'gap' => 70,
        'direction' => 'to_right',
        'pause_on_hover' => true,
        'closable' => true,
        'starts_at' => null,
        'ends_at' => null,
    ];

    public function __construct(private readonly SettingsService $settings) {}

    /**
     * @return array<string, mixed>
     */
    public function current(): array
    {
        return [...self::DEFAULTS, ...(array) $this->settings->get(SettingsService::ANNOUNCEMENT, [])];
    }

    /**
     * The whole group to store. The keys of a message are in the order MySQL's JSON keeps them
     * (shorter first), so saving the same messages again is not a change in the audit log.
     *
     * @param  array<string, mixed>  $data  Validated AnnouncementSettings
     * @return array<string, mixed>
     */
    public function normalize(array $data): array
    {
        $value = [...self::DEFAULTS, ...array_intersect_key($data, self::DEFAULTS)];

        $value['messages'] = array_map(fn (array $message): array => [
            'link' => $message['link'] ?? null,
            'text_ar' => $message['text_ar'],
            'text_en' => $message['text_en'] ?? null,
        ], array_values($value['messages']));

        foreach (['is_active', 'badge_visible', 'pause_on_hover', 'closable'] as $field) {
            $value[$field] = filter_var($value[$field], FILTER_VALIDATE_BOOLEAN);
        }

        foreach (['speed', 'gap'] as $field) {
            $value[$field] = (int) $value[$field];
        }

        foreach (['starts_at', 'ends_at'] as $field) {
            $value[$field] = LocalTime::toUtc($value[$field])?->toIso8601ZuluString();
        }

        return $value;
    }

    /**
     * PublicAnnouncement in one language, or null when the bar is off, outside its dates or has no
     * message in that language. A message without English text is left out in English.
     *
     * @return array<string, mixed>|null
     */
    public function forStore(string $locale): ?array
    {
        $bar = $this->current();
        $language = $locale === 'en' ? 'en' : 'ar';

        if (! $bar['is_active'] || ! $this->isWithinDates($bar)) {
            return null;
        }

        $messages = array_values(array_filter($bar['messages'], fn (array $message) => filled($message["text_{$language}"])));

        if ($messages === []) {
            return null;
        }

        return [
            'version' => $this->version($bar['messages']),
            'messages' => array_map(fn (array $message) => ['text' => $message["text_{$language}"], 'link' => $message['link']], $messages),
            'badge' => $bar['badge_visible'] && filled($bar["badge_{$language}"]) ? $bar["badge_{$language}"] : null,
            'background_color' => $bar['background_color'],
            'text_color' => $bar['text_color'],
            'speed' => $bar['speed'],
            'gap' => $bar['gap'],
            'direction' => $bar['direction'],
            'pause_on_hover' => $bar['pause_on_hover'],
            'closable' => $bar['closable'],
        ];
    }

    /**
     * Whether an active bar started or ended after $since, up to $now.
     */
    public function switchedBetween(Carbon $since, Carbon $now): bool
    {
        $bar = $this->current();

        return $bar['is_active'] && collect([$bar['starts_at'], $bar['ends_at']])
            ->filter()
            ->contains(fn (string $date) => Carbon::parse($date)->greaterThan($since) && Carbon::parse($date)->lessThanOrEqualTo($now));
    }

    /**
     * @param  array<string, mixed>  $bar
     */
    private function isWithinDates(array $bar): bool
    {
        return ($bar['starts_at'] === null || Carbon::parse($bar['starts_at'])->lessThanOrEqualTo(now()))
            && ($bar['ends_at'] === null || Carbon::parse($bar['ends_at'])->greaterThan(now()));
    }

    /**
     * Changes only with the messages, all languages together, so a visitor who closed the bar sees it
     * again only when it says something new.
     *
     * @param  list<array{link: ?string, text_ar: string, text_en: ?string}>  $messages
     */
    private function version(array $messages): string
    {
        $content = array_map(fn (array $message) => [$message['text_ar'], $message['text_en'], $message['link']], $messages);

        return substr(hash('sha256', json_encode($content, JSON_THROW_ON_ERROR)), 0, 12);
    }
}
