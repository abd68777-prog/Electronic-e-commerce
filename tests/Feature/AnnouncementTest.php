<?php

use App\Jobs\RevalidateStorefront;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\Storefront\RevalidateBuffer;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    $this->withHeader('Accept-Language', '');
    $this->withToken(User::factory()->owner()->create()->createToken('admin', ['admin'])->plainTextToken);
});

/**
 * Saves an active bar with one message in both languages, changed by $data.
 *
 * @param  array<string, mixed>  $data
 */
function saveBar(array $data = []): TestResponse
{
    return test()->putJson(route('admin.settings.announcement.update'), [
        'is_active' => true,
        'messages' => [['text_ar' => 'توصيل مجاني', 'text_en' => 'Free delivery', 'link' => '/c/mobiles']],
        ...$data,
    ]);
}

/**
 * @return array<string, mixed>|null
 */
function publicBar(string $locale = 'ar'): ?array
{
    return test()->getJson('/api/v1/settings/public', ['Accept-Language' => $locale])->assertOk()->json('data.announcement');
}

describe('panel', function () {
    it('returns the defaults, off, before the first save', function () {
        $this->getJson(route('admin.settings.announcement'))->assertOk()->assertExactJson(['data' => [
            'is_active' => false,
            'messages' => [[
                'text_ar' => 'احصل على توصيل 5 منتجات بنفس تكلفة توصيل منتج واحد فقط! ضمن فاتورة واحدة!',
                'text_en' => null,
                'link' => null,
            ]],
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
        ]]);
        expect(publicBar())->toBeNull();
    });

    it('replaces the group, audits what changed once, and refreshes the settings', function () {
        config(['smartlife.revalidate.url' => 'https://store.test/api/revalidate']);
        Queue::fake([RevalidateStorefront::class]);
        saveBar(['speed' => 50, 'badge_visible' => false, 'badge_ar' => null, 'badge_en' => null, 'starts_at' => '2026-12-30T10:00'])
            ->assertOk()
            ->assertJsonPath('data.speed', 50)
            ->assertJsonPath('data.badge_ar', null)
            // Without a zone it is Damascus time.
            ->assertJsonPath('data.starts_at', '2026-12-30T07:00:00Z');

        $again = saveBar(['badge_visible' => false, 'badge_ar' => null, 'badge_en' => null, 'starts_at' => '2026-12-30T10:00'])->assertOk();

        expect($again->json('data.speed'))->toBe(24);
        $logs = AuditLog::query()->where('action', 'settings.announcement_updated')->orderBy('id')->get();
        expect($logs)->toHaveCount(2)
            ->and($logs[1]->before)->toBe(['speed' => 50])
            ->and($logs[1]->after)->toBe(['speed' => 24]);
        Queue::assertPushed(RevalidateStorefront::class, fn (RevalidateStorefront $job) => $job->tags === ['settings']);
    });

    it('refuses wrong values and names the place of a message', function (array $data, string $key) {
        saveBar($data)->assertUnprocessable()->assertJsonValidationErrors([$key], 'details');
        expect(AuditLog::query()->count())->toBe(0);
    })->with([
        'no Arabic text' => [['messages' => [['text_ar' => '']]], 'messages.0.text_ar'],
        'a tag' => [['messages' => [['text_ar' => 'نص'], ['text_ar' => '<b>نص</b>']]], 'messages.1.text_ar'],
        'a long text' => [['messages' => [['text_ar' => str_repeat('ا', 201)]]], 'messages.0.text_ar'],
        'a tag in English' => [['messages' => [['text_ar' => 'نص', 'text_en' => '<i>x</i>']]], 'messages.0.text_en'],
        '11 messages' => [['messages' => array_fill(0, 11, ['text_ar' => 'نص'])], 'messages'],
        'a visible badge without text' => [['badge_visible' => true, 'badge_ar' => ''], 'badge_ar'],
        'a long badge' => [['badge_ar' => str_repeat('ا', 31)], 'badge_ar'],
        'a short colour' => [['background_color' => '#FFF'], 'background_color'],
        'a named colour' => [['text_color' => 'white'], 'text_color'],
        'too slow' => [['speed' => 9], 'speed'],
        'too fast' => [['speed' => 101], 'speed'],
        'a small gap' => [['gap' => 19], 'gap'],
        'a large gap' => [['gap' => 301], 'gap'],
        'another direction' => [['direction' => 'up'], 'direction'],
        'an end before the start' => [['starts_at' => '2026-12-30T10:00', 'ends_at' => '2026-12-30T10:00'], 'ends_at'],
    ]);

    it('takes a path of the store or an http address as a link', function (string $link) {
        saveBar(['messages' => [['text_ar' => 'نص', 'link' => $link]]])->assertOk()->assertJsonPath('data.messages.0.link', $link);
    })->with(['/', '/c/mobiles?sort=newest', 'http://example.com', 'https://example.com/a#b']);

    it('refuses any other link', function (string $link) {
        saveBar(['messages' => [['text_ar' => 'نص'], ['text_ar' => 'نص'], ['text_ar' => 'نص', 'link' => $link]]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['messages.2.link'], 'details');
    })->with([
        'another host' => ['//evil.com'],
        'a backslash' => ['/\\evil.com'],
        'a script' => ['javascript:alert(1)'],
        'data' => ['data:text/html,x'],
        'a space' => ['/c/mo biles'],
        'a line break' => ["/c\n/evil"],
        'no host' => ['https://'],
        'a relative path' => ['c/mobiles'],
        'too long' => ['/'.str_repeat('a', 500)],
    ]);
});

describe('store', function () {
    it('shows the bar in the language of the request', function () {
        saveBar(['messages' => [
            ['text_ar' => 'توصيل مجاني', 'text_en' => 'Free delivery', 'link' => '/c/mobiles'],
            ['text_ar' => 'بالعربية فقط'],
        ], 'badge_en' => null])->assertOk();

        $arabic = publicBar();
        $english = publicBar('en');

        expect($arabic)->toBe([
            'version' => $arabic['version'],
            'messages' => [['text' => 'توصيل مجاني', 'link' => '/c/mobiles'], ['text' => 'بالعربية فقط', 'link' => null]],
            'badge' => 'عروض حصرية',
            'background_color' => '#0167A0',
            'text_color' => '#FFFFFF',
            'speed' => 24,
            'gap' => 70,
            'direction' => 'to_right',
            'pause_on_hover' => true,
            'closable' => true,
        ])
            ->and($english['messages'])->toBe([['text' => 'Free delivery', 'link' => '/c/mobiles']])
            ->and($english['badge'])->toBeNull()
            ->and($english['version'])->toBe($arabic['version'])->not->toBeEmpty();
    });

    it('is null without a message in the language', function () {
        saveBar(['messages' => [['text_ar' => 'بالعربية فقط']]])->assertOk();

        expect(publicBar('en'))->toBeNull()->and(publicBar())->not->toBeNull();

        saveBar(['messages' => []])->assertOk()->assertJsonPath('data.messages', []);
        expect(publicBar())->toBeNull();
    });

    it('hides the badge that is turned off', function () {
        saveBar(['badge_visible' => false, 'badge_ar' => 'عرض'])->assertOk();

        expect(publicBar()['badge'])->toBeNull();
    });

    it('changes the version only when the messages change', function () {
        $first = ['text_ar' => 'أول', 'text_en' => 'First'];
        $second = ['text_ar' => 'ثان'];
        $version = function (array $data): string {
            saveBar($data)->assertOk();

            return publicBar()['version'];
        };
        $base = $version(['messages' => [$first, $second]]);

        expect($version(['messages' => [$first, $second], 'speed' => 90, 'text_color' => '#000000', 'badge_ar' => 'جديد']))->toBe($base)
            ->and($version(['messages' => [$second, $first]]))->not->toBe($base)
            ->and($version(['messages' => [$first]]))->not->toBe($base)
            ->and($version(['messages' => [$first, [...$second, 'link' => '/']]]))->not->toBe($base)
            ->and($version(['messages' => [$first, [...$second, 'text_en' => 'Second']]]))->not->toBe($base);
    });

    it('shows only inside its dates, and refreshes the settings when it starts and ends', function () {
        $this->travelTo('2026-12-20 08:00:00');
        saveBar(['starts_at' => '2026-12-20T08:30:00Z', 'ends_at' => '2026-12-20T09:00:00Z'])->assertOk();
        $run = function (string $time): array {
            $this->travelTo($time);
            app()->forgetScopedInstances();
            $this->artisan('banners:revalidate')->assertSuccessful();

            return [app(RevalidateBuffer::class)->pending(), publicBar() !== null];
        };

        expect($run('2026-12-20 08:29:00'))->toBe([[], false])
            ->and($run('2026-12-20 08:30:00'))->toBe([['settings'], true])
            ->and($run('2026-12-20 08:31:00'))->toBe([[], true])
            ->and($run('2026-12-20 09:00:00'))->toBe([['settings'], false]);
    });

    it('does not refresh for the dates of a bar that is off', function () {
        $this->travelTo('2026-12-20 08:00:00');
        saveBar(['is_active' => false, 'starts_at' => '2026-12-20T08:30:00Z'])->assertOk();
        app()->forgetScopedInstances();
        $this->travelTo('2026-12-20 08:31:00');

        $this->artisan('banners:revalidate')->assertSuccessful();

        expect(app(RevalidateBuffer::class)->pending())->toBe([]);
    });
});
