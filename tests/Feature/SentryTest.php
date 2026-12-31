<?php

use App\Exceptions\ApiException;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Sentry\ClientBuilder;
use Sentry\Event;
use Sentry\Options;
use Sentry\SentrySdk;
use Sentry\Serializer\PayloadSerializer;
use Sentry\State\Hub;
use Sentry\State\HubInterface;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;

/**
 * Turns Sentry on with this project's configuration, and keeps what it would send instead of sending it.
 *
 * @return ArrayObject<int, Event>
 */
function captureSentry(): ArrayObject
{
    $sent = new ArrayObject;
    // The SDK's log buffer outlives a test: what an earlier one left is dropped.
    Sentry\logger()->flush();
    config(['sentry.dsn' => 'https://public@sentry.invalid/1']);

    $client = app(ClientBuilder::class)->setTransport(new class($sent) implements TransportInterface
    {
        public function __construct(private readonly ArrayObject $sent) {}

        public function send(Event $event): Result
        {
            $this->sent[] = $event;

            return new Result(ResultStatus::success(), $event);
        }

        public function close(?int $timeout = null): Result
        {
            return new Result(ResultStatus::success());
        }
    })->getClient();

    $hub = new Hub($client);
    app()->instance(HubInterface::class, $hub);
    SentrySdk::setCurrentHub($hub);

    return $sent;
}

it('sends an unexpected error without the customer data in it', function () {
    Route::post('api/v1/broken', fn () => DB::insert('insert into nowhere (phone, email) values (?, ?)', [request('phone'), request('email')]));
    $user = User::factory()->create();
    // Random, because the event also carries the lines of code around the error, and this file is one of them.
    $body = ['phone' => '+9639'.fake()->numerify('########'), 'email' => fake()->unique()->safeEmail(), 'password' => Str::random(20)];
    $token = Str::random(20);
    $sent = captureSentry();

    $this->actingAs($user)->postJson("/api/v1/broken?token={$token}", $body)->assertStatus(500);

    expect($sent)->toHaveCount(1)
        ->and($sent[0]->getExceptions()[0]->getValue())->toContain('SQLSTATE[42S02]')->toContain('nowhere')->not->toContain('SQL: ');

    $payload = (new PayloadSerializer(new Options))->serialize($sent[0]);

    foreach ([...$body, $token, $user->email, $user->name] as $secret) {
        expect($payload)->not->toContain($secret);
    }

    expect($sent[0]->getUser()?->getId())->toBeNull()
        ->and($sent[0]->getUser()?->getIpAddress())->toBeNull();
});

it('does not send the answers a client is meant to get', function () {
    Route::get('api/v1/conflict', fn () => throw ApiException::make('STATE_CONFLICT', 409));
    $sent = captureSentry();

    $this->getJson('/api/v1/conflict')->assertStatus(409);
    $this->getJson('/api/v1/products/unknown')->assertNotFound();
    $this->postJson('/api/v1/auth/login', [])->assertUnprocessable();
    $this->getJson('/api/v1/health')->assertStatus(503);

    expect($sent)->toHaveCount(0);
});

it('sends the log lines from warning up, masked', function () {
    config(['logging.channels.sentry_logs.level' => config('sentry.logs_channel_level')]);
    $sent = captureSentry();

    Log::channel('sentry_logs')->info('Routine');
    Log::channel('sentry_logs')->error('Mail to sami@example.com failed', ['phone' => '0944123456', 'attempt' => 3]);
    Sentry\logger()->flush();

    expect($sent)->toHaveCount(1)->and($sent[0]->getLogs())->toHaveCount(1);
    $log = $sent[0]->getLogs()[0];

    expect($log->getBody())->toBe('Mail to [email] failed')
        ->and($log->attributes()->toSimpleArray())->toMatchArray(['phone' => '[phone]', 'attempt' => 3]);
});

it('names the server and the release from the monitoring settings', function () {
    putenv('MONITOR_ENV=staging');
    putenv('APP_RELEASE=v9.9.9');
    $_ENV['MONITOR_ENV'] = $_SERVER['MONITOR_ENV'] = 'staging';
    $_ENV['APP_RELEASE'] = $_SERVER['APP_RELEASE'] = 'v9.9.9';

    try {
        $config = require config_path('sentry.php');
    } finally {
        putenv('MONITOR_ENV=');
        putenv('APP_RELEASE');
        $_ENV['MONITOR_ENV'] = $_SERVER['MONITOR_ENV'] = '';
        unset($_ENV['APP_RELEASE'], $_SERVER['APP_RELEASE']);
    }

    expect($config['environment'])->toBe('staging')
        ->and($config['release'])->toBe('v9.9.9')
        ->and($config['traces_sample_rate'])->toBe(0.1);
});
