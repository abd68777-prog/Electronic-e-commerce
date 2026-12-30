<?php

use App\Models\AdminNotification;
use App\Models\AdminNotificationRead;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;

it('schedules the backups, the exchange rate, the pruning and the token cleanup in Damascus time', function () {
    $events = collect(app(Schedule::class)->events())->mapWithKeys(fn ($event) => [
        trim(str($event->command)->after('artisan')->replace(["'", '"'], '')) => [$event->expression, $event->timezone],
    ]);

    expect($events->all())->toMatchArray([
        'backup:run' => ['0 3 * * *', 'Asia/Damascus'],
        'backup:clean' => ['30 3 * * *', 'Asia/Damascus'],
        'exchange-rate:fetch' => ['0 10,14,18 * * *', 'Asia/Damascus'],
        'model:prune' => ['0 4 * * *', 'Asia/Damascus'],
        'queue:prune-failed --hours=168' => ['0 0 * * 0', 'Asia/Damascus'],
        'sanctum:prune-expired --hours=24' => ['0 0 * * *', 'Asia/Damascus'],
    ]);
});

it('prunes notifications older than 90 days with their reads', function () {
    $user = User::factory()->owner()->create();
    $old = AdminNotification::factory()->create(['created_at' => now()->subDays(91)]);
    $recent = AdminNotification::factory()->create(['created_at' => now()->subDays(89)]);
    AdminNotificationRead::query()->insert([
        ['notification_id' => $old->id, 'user_id' => $user->id, 'read_at' => now()],
        ['notification_id' => $recent->id, 'user_id' => $user->id, 'read_at' => now()],
    ]);

    $this->artisan('model:prune', ['--model' => [AdminNotification::class]])->assertSuccessful();

    expect(AdminNotification::query()->pluck('id')->all())->toBe([$recent->id])
        ->and(AdminNotificationRead::query()->pluck('notification_id')->all())->toBe([$recent->id]);
});
