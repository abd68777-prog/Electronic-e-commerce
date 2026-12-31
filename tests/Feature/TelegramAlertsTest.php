<?php

use App\Models\AdminNotification;
use App\Models\AuditLog;
use App\Services\Monitoring\Heartbeats;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

const TELEGRAM_URL = 'https://api.telegram.org/bot123:secret/sendMessage';

beforeEach(function () {
    config([
        'smartlife.monitor.telegram' => ['token' => '123:secret', 'chat_id' => '-100'],
        'smartlife.monitor.environment' => 'production',
    ]);
    Http::preventStrayRequests();
});

class BrokenJobForAlerts implements ShouldQueue
{
    public function __construct(private readonly string $reason = 'Render failed') {}

    public function handle(): void
    {
        throw new RuntimeException($this->reason);
    }
}

class OtherBrokenJobForAlerts extends BrokenJobForAlerts {}

function failJob(string $job = BrokenJobForAlerts::class, string $reason = 'Render failed'): void
{
    // A block, so the job is dispatched (and fails) inside rescue().
    rescue(function () use ($job, $reason): void {
        dispatch(new $job($reason));
    }, report: false);
}

/**
 * The texts Telegram was asked to send.
 *
 * @return list<string>
 */
function telegramTexts(): array
{
    return Http::recorded()->map(fn (array $pair): string => $pair[0]['text'])->values()->all();
}

/**
 * Runs the check every minute, as the scheduler does.
 */
function checkWorkersFor(int $minutes, bool $workerRuns = false): void
{
    foreach (range(1, $minutes) as $minute) {
        test()->travel(1)->minutes();

        if ($workerRuns) {
            app(Heartbeats::class)->beatQueue('default');
        }

        test()->artisan('app:check-queue-workers')->assertSuccessful();
    }
}

it('names the server first in every message', function (?string $environment, string $header) {
    config(['smartlife.monitor.environment' => $environment]);
    Http::fake([TELEGRAM_URL => Http::response(['ok' => true])]);

    failJob();

    Http::assertSent(fn (Request $request): bool => $request['chat_id'] === '-100'
        && str_starts_with($request['text'], "{$header} | Smart Life API\n⚠️ فشلت مهمة: BrokenJobForAlerts\n"));
})->with([
    'production' => ['production', '🔴 PRODUCTION'],
    'staging' => ['staging', '🧪 STAGING'],
    'not set' => [null, '❓ ENV غير محدد'],
    'another one' => ['local', '❓ LOCAL'],
]);

it('tells of a failed job once in ten minutes for each kind of job', function () {
    $this->freezeTime();
    Http::fake([TELEGRAM_URL => Http::response(['ok' => true])]);

    failJob();
    failJob();
    Http::assertSentCount(1);

    failJob(OtherBrokenJobForAlerts::class);
    Http::assertSentCount(2);

    $this->travel(601)->seconds();
    failJob();
    Http::assertSentCount(3);
});

it('tries again at the next failure when Telegram did not take the alert', function () {
    Http::fake([TELEGRAM_URL => Http::sequence()->push(['ok' => false], 500)->push(['ok' => true])]);

    failJob();
    failJob();
    failJob();

    Http::assertSentCount(2);
});

it('masks customers data in the reason', function () {
    Http::fake([TELEGRAM_URL => Http::response(['ok' => true])]);

    failJob(reason: 'No answer for sami@example.com, 0944 123 456');

    expect(telegramTexts()[0])->toContain('السبب: RuntimeException: No answer for [email], [phone]');
});

it('sends nothing without a token or a chat', function (string $missing) {
    config(["smartlife.monitor.telegram.{$missing}" => null]);
    Http::fake();

    failJob();

    Http::assertNothingSent();
})->with(['token', 'chat_id']);

it('never throws and never logs the token when Telegram cannot be reached', function () {
    Http::fake([TELEGRAM_URL => fn () => throw new ConnectionException('Could not resolve '.TELEGRAM_URL)]);
    Log::spy();

    failJob();

    Log::shouldHaveReceived('error')->with('Telegram alert not sent', ['reason' => ConnectionException::class])->once();
});

it('tells that the queue has no worker after five minutes, every hour, and that one is back', function () {
    $this->travelTo('2026-12-31 11:00:00');
    Http::fake([TELEGRAM_URL => Http::response(['ok' => true])]);
    checkWorkersFor(5, workerRuns: true);

    checkWorkersFor(5);
    Http::assertNothingSent();

    checkWorkersFor(1);
    expect(telegramTexts())->toHaveCount(1)
        ->and(telegramTexts()[0])->toStartWith("🔴 PRODUCTION | Smart Life API\n⛔ الطابور default بلا عامل منذ 6 دقيقة");

    checkWorkersFor(59);
    expect(telegramTexts())->toHaveCount(1);

    checkWorkersFor(1);
    expect(telegramTexts())->toHaveCount(2)
        ->and(telegramTexts()[1])->toContain('بلا عامل منذ 66 دقيقة');

    checkWorkersFor(3, workerRuns: true);
    expect(telegramTexts())->toHaveCount(3)
        ->and(telegramTexts()[2])->toContain('✅ رجع عامل الطابور default بعد توقف نحو 67 دقيقة');
});

it('gives the worker five minutes after a fresh start and after a pause of the scheduler', function () {
    $this->travelTo('2026-12-31 11:00:00');
    Http::fake([TELEGRAM_URL => Http::response(['ok' => true])]);

    // No heartbeat yet, then one, then the scheduler stops for an hour and the worker is slow to answer.
    checkWorkersFor(5);
    checkWorkersFor(1, workerRuns: true);
    $this->travel(1)->hours();
    checkWorkersFor(5);
    checkWorkersFor(1, workerRuns: true);

    Http::assertNothingSent();

    $this->travel(1)->hours();
    checkWorkersFor(6);
    Http::assertSentCount(1);
});

it('repeats the alert of a stopped worker every minute until Telegram takes it', function () {
    $this->travelTo('2026-12-31 11:00:00');
    Http::fake([TELEGRAM_URL => Http::sequence()->push([], 502)->push(['ok' => true])]);
    app(Heartbeats::class)->beatQueue('default');

    checkWorkersFor(6);
    Http::assertSentCount(1);
    checkWorkersFor(5);
    Http::assertSentCount(2);
});

it('is checked every minute by the scheduler', function () {
    $this->travelTo('2026-12-31 11:00:00');
    Http::fake();

    $this->artisan('schedule:run')->assertSuccessful();

    expect(Cache::get('scheduler:tasks'))->toContain(['command' => 'app:check-queue-workers', 'expression' => '* * * * *', 'timezone' => 'UTC']);
});

it('hides the alerts from the owner', function () {
    $this->travelTo('2026-12-31 11:00:00');
    Http::fake([TELEGRAM_URL => Http::response(['ok' => true])]);

    failJob();
    checkWorkersFor(7);

    Http::assertSentCount(2);
    expect(AdminNotification::query()->count())->toBe(0)
        ->and(AuditLog::query()->count())->toBe(0);
});
