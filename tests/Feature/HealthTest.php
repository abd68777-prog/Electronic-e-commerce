<?php

use App\Enums\EmailStatus;
use App\Models\AdminNotification;
use App\Models\AuditLog;
use App\Models\EmailLog;
use App\Models\ExchangeRate;
use App\Services\Monitoring\Heartbeats;
use App\Services\Monitoring\ScheduleLog;
use Illuminate\Cache\ArrayStore;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

// The test client asks for English unless told otherwise.
beforeEach(fn () => $this->withHeader('Accept-Language', 'ar'));

function beatAll(): void
{
    app(Heartbeats::class)->beatScheduler();
    app(Heartbeats::class)->beatQueue('default');
}

/**
 * Asks for a path while the default database cannot be reached.
 */
function getWithoutDatabase(string $path, array $headers = []): TestResponse
{
    $default = config('database.default');
    config([
        'database.connections.unreachable' => [...config("database.connections.{$default}"), 'host' => '127.0.0.1', 'port' => 1],
        'database.default' => 'unreachable',
    ]);

    try {
        return test()->getJson($path, $headers);
    } finally {
        config(['database.default' => $default]);
    }
}

function failedJob(string $job, string $failedAt): array
{
    return [
        'uuid' => (string) Str::uuid(),
        'connection' => 'database',
        'queue' => 'default',
        'payload' => json_encode(['displayName' => $job, 'data' => ['command' => 'phone 0933111222']]),
        'exception' => 'RuntimeException: secret reason',
        'failed_at' => $failedAt,
    ];
}

it('answers 200 with every check while everything works', function () {
    $this->freezeTime();
    config(['smartlife.monitor.environment' => 'staging']);
    beatAll();

    $response = $this->getJson('/api/v1/health')->assertOk()
        ->assertJsonPath('data.status', 'ok')
        ->assertJsonPath('data.environment', 'staging')
        ->assertJsonPath('data.checks.database.status', 'ok')
        ->assertJsonPath('data.checks.cache.status', 'ok')
        ->assertJsonPath('data.checks.queue', ['status' => 'ok', 'last_heartbeat_at' => now()->toIso8601ZuluString(), 'age_seconds' => 0])
        ->assertJsonPath('data.checks.scheduler.status', 'ok')
        ->assertJsonStructure(['data' => ['server_time', 'checks' => ['disk' => ['used_percent', 'free_gb', 'total_gb']]]]);

    expect($response->headers->get('Cache-Control'))->toContain('no-store');
});

it('answers 503 and names the queue worker after 300 seconds without its heartbeat', function () {
    $this->freezeTime();
    beatAll();
    $this->travel(300)->seconds();
    $this->getJson('/api/v1/health')->assertOk();

    $this->travel(1)->seconds();
    app(Heartbeats::class)->beatScheduler();

    $response = $this->getJson('/api/v1/health')->assertStatus(503)
        ->assertJsonPath('code', 'SERVICE_UNAVAILABLE')
        ->assertJsonPath('message', 'خدمات لا تعمل: عامل المهام (queue)')
        ->assertJsonPath('details.checks.queue.status', 'failed')
        ->assertJsonPath('details.checks.queue.age_seconds', 301)
        ->assertJsonPath('details.checks.scheduler.status', 'ok')
        ->assertJsonPath('details.checks.database.status', 'ok');

    expect($response->headers->get('Cache-Control'))->toContain('no-store');
});

it('blames only the scheduler when it stopped, since it sends the queue its heartbeat', function () {
    $this->freezeTime();
    beatAll();
    $this->travel(301)->seconds();

    $this->getJson('/api/v1/health')->assertStatus(503)
        ->assertJsonPath('message', 'خدمات لا تعمل: المجدول (scheduler)')
        ->assertJsonPath('details.checks.scheduler.status', 'failed')
        ->assertJsonPath('details.checks.queue.status', 'unknown')
        ->assertJsonPath('details.checks.queue.age_seconds', 301);
});

it('answers 503 before the first heartbeat', function () {
    $this->getJson('/api/v1/health', ['Accept-Language' => 'en'])->assertStatus(503)
        ->assertJsonPath('message', 'Services not working: scheduler')
        ->assertJsonPath('details.checks.scheduler', ['status' => 'failed', 'last_heartbeat_at' => null, 'age_seconds' => null]);
});

it('answers 503 without the reason while the database is down, and logs the reason', function () {
    beatAll();
    Log::spy();

    $response = getWithoutDatabase('/api/v1/health')->assertStatus(503)
        ->assertJsonPath('message', 'خدمات لا تعمل: قاعدة البيانات')
        ->assertJsonPath('details.checks.database', ['status' => 'failed', 'latency_ms' => null]);

    expect($response->getContent())->not->toContain('SQLSTATE')->not->toContain('127.0.0.1');
    Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context): bool => $message === 'Health check failed: database'
        && str_contains($context['reason'], 'SQLSTATE'));
});

it('does not blame the queue and the scheduler while the cache is down', function () {
    Cache::extend('broken', fn () => Cache::repository(new class extends ArrayStore
    {
        public function put($key, $value, $seconds): bool
        {
            throw new RuntimeException('cache table is gone');
        }
    }));
    config(['cache.stores.broken' => ['driver' => 'broken'], 'cache.default' => 'broken']);

    $response = $this->getJson('/api/v1/health')->assertStatus(503)
        ->assertJsonPath('message', 'خدمات لا تعمل: الكاش')
        ->assertJsonPath('details.checks.cache.status', 'failed')
        ->assertJsonPath('details.checks.queue.status', 'unknown')
        ->assertJsonPath('details.checks.scheduler.status', 'unknown');

    expect($response->getContent())->not->toContain('cache table is gone');
});

it('hides every failure from the owner', function () {
    $this->getJson('/api/v1/health')->assertStatus(503);
    getWithoutDatabase('/api/v1/health')->assertStatus(503);

    expect(AdminNotification::query()->count())->toBe(0)
        ->and(AuditLog::query()->count())->toBe(0);
});

it('writes both heartbeats every minute from the schedule', function () {
    $this->travelTo('2026-12-31 11:01:00');

    $this->artisan('schedule:run')->assertSuccessful();

    expect(app(Heartbeats::class)->scheduler()?->toDateTimeString())->toBe('2026-12-31 11:01:00')
        ->and(app(Heartbeats::class)->queue()?->toDateTimeString())->toBe('2026-12-31 11:01:00');
});

it('refuses the metrics without the right key', function (?string $configured, ?string $sent) {
    config(['smartlife.monitor.key' => $configured]);

    $this->getJson('/api/v1/health/metrics', $sent === null ? [] : ['X-Monitor-Key' => $sent])
        ->assertUnauthorized()->assertJsonPath('code', 'UNAUTHENTICATED');
})->with([
    'no key sent' => ['monitor-secret', null],
    'a wrong key' => ['monitor-secret', 'guess'],
    'no key configured' => [null, ''],
    'an empty key configured' => ['', ''],
]);

it('gives the metrics of every group', function () {
    config([
        'smartlife.monitor.key' => 'monitor-secret',
        'smartlife.monitor.environment' => 'production',
        'smartlife.monitor.release' => 'v9.9.9',
        'backup.backup.destination.disks' => ['backups'],
        'backup.backup.name' => 'smartlife-backups',
    ]);
    Storage::fake('backups')->put('smartlife-backups/2026-12-31-00-00-00.zip', str_repeat('x', 1024 * 1024));
    $this->travelTo('2026-12-31 11:00:00');
    beatAll();

    DB::table('failed_jobs')->insert([
        failedJob('App\\Jobs\\RevalidateStorefront', '2026-12-31 10:00:00'),
        failedJob('App\\Jobs\\RevalidateStorefront', '2026-12-30 11:00:01'),
        failedJob('App\\Jobs\\ProcessProductImage', '2026-12-31 09:00:00'),
        failedJob('App\\Jobs\\ProcessProductImage', '2026-12-30 10:59:59'),
    ]);
    EmailLog::factory()->create(['status' => EmailStatus::Failed, 'to_email' => 'customer@example.com', 'error' => 'mailbox full']);
    EmailLog::factory()->create(['status' => EmailStatus::Sent]);
    ExchangeRate::query()->create(['rate' => '13131.00', 'checked_at' => now()->subHours(25)]);

    $response = $this->getJson('/api/v1/health/metrics', ['X-Monitor-Key' => 'monitor-secret'])->assertOk()
        ->assertJsonPath('data.environment', 'production')
        ->assertJsonPath('data.app', ['release' => 'v9.9.9', 'php' => PHP_VERSION, 'laravel' => app()->version()])
        ->assertJsonPath('data.database.pending_migrations', 0)
        ->assertJsonPath('data.queue.failed_24h', 3)
        ->assertJsonPath('data.queue.failed_24h_by_job', [['job' => 'RevalidateStorefront', 'count' => 2], ['job' => 'ProcessProductImage', 'count' => 1]])
        ->assertJsonPath('data.queue.is_stale', false)
        ->assertJsonPath('data.scheduler.last_heartbeat_at', '2026-12-31T11:00:00Z')
        ->assertJsonPath('data.backup', [['disk' => 'backups', 'is_reachable' => true, 'last_backup_at' => '2026-12-31T00:00:00Z', 'size_mb' => 1]])
        ->assertJsonPath('data.external.sp_today', ['mode' => 'auto', 'checked_at' => '2026-12-30T10:00:00Z', 'failed_at' => null, 'is_stale' => true])
        ->assertJsonPath('data.external.emails.failed_24h', 1)
        ->assertJsonStructure(['data' => [
            'database' => ['latency_ms', 'connections', 'max_connections', 'slow_queries', 'uptime_seconds', 'size_mb'],
            'server' => ['load', 'cpu_cores', 'memory', 'disk', 'uptime_seconds'],
        ]]);

    expect($response->headers->get('Cache-Control'))->toContain('no-store')
        // Nothing about a customer, no price and no error text.
        ->and($response->getContent())->not->toContain('customer@example.com')->not->toContain('mailbox full')
        ->not->toContain('0933111222')->not->toContain('secret reason')->not->toContain('13131');
});

it('counts the waiting jobs and the age of the oldest', function () {
    config(['smartlife.monitor.key' => 'monitor-secret', 'queue.default' => 'database']);
    $this->travelTo('2026-12-31 11:00:00');
    $job = ['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'created_at' => now()->timestamp];
    DB::table('jobs')->insert([
        [...$job, 'reserved_at' => null, 'available_at' => now()->subSeconds(90)->timestamp],
        [...$job, 'reserved_at' => null, 'available_at' => now()->subSeconds(10)->timestamp],
        [...$job, 'reserved_at' => null, 'available_at' => now()->addMinute()->timestamp],
        [...$job, 'reserved_at' => now()->timestamp, 'available_at' => now()->subSeconds(500)->timestamp],
    ]);

    $this->getJson('/api/v1/health/metrics', ['X-Monitor-Key' => 'monitor-secret'])->assertOk()
        ->assertJsonPath('data.queue.pending', 2)
        ->assertJsonPath('data.queue.delayed', 1)
        ->assertJsonPath('data.queue.reserved', 1)
        ->assertJsonPath('data.queue.oldest_pending_seconds', 90);
});

it('reports the last run of each scheduled command', function () {
    config(['smartlife.monitor.key' => 'monitor-secret']);
    $this->travelTo('2026-12-31 11:00:00');
    $schedule = app(Schedule::class);
    app(ScheduleLog::class)->saveTasks($schedule);
    $events = collect($schedule->events());
    $prune = $events->first(fn ($event) => str_contains((string) $event->command, 'model:prune'));
    $backup = $events->first(fn ($event) => str_contains((string) $event->command, 'backup:run'));

    $prune->exitCode = 0;
    event(new ScheduledTaskFinished($prune, 1.25));
    // A command that exits with an error is reported twice.
    $backup->exitCode = 1;
    event(new ScheduledTaskFinished($backup, 2));
    event(new ScheduledTaskFailed($backup, new Exception('secret reason'), 2));

    $response = $this->getJson('/api/v1/health/metrics', ['X-Monitor-Key' => 'monitor-secret'])->assertOk();
    $tasks = collect($response->json('data.scheduler.tasks'))->keyBy('command');

    expect($tasks['model:prune'])->toBe([
        'command' => 'model:prune',
        'expression' => '0 4 * * *',
        'timezone' => 'Asia/Damascus',
        'last_run' => ['finished_at' => '2026-12-31T11:00:00Z', 'duration_ms' => 1250, 'ok' => true],
    ])
        ->and($tasks['backup:run']['last_run']['ok'])->toBeFalse()
        ->and($tasks['queue:prune-failed --hours=168']['last_run'])->toBeNull()
        ->and($tasks)->toHaveKey('QueueHeartbeat');
});

it('still gives the other metrics while the database is down', function () {
    config(['smartlife.monitor.key' => 'monitor-secret', 'queue.failed.database' => 'unreachable']);
    beatAll();

    getWithoutDatabase('/api/v1/health/metrics', ['X-Monitor-Key' => 'monitor-secret'])->assertOk()
        ->assertJsonPath('data.database', null)
        ->assertJsonPath('data.queue', null)
        ->assertJsonPath('data.external', null)
        ->assertJsonPath('data.scheduler.is_stale', false)
        ->assertJsonStructure(['data' => ['server' => ['disk' => ['free_gb']]]]);
});
