<?php

namespace App\Services;

use App\Auth\Abilities;
use App\Models\AdminNotification;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * Panel notifications: one row for every admin account, read state per account in
 * admin_notification_reads. trader.* notifications are only for accounts with traders.manage,
 * exchange_rate.* (FX1) for accounts with settings.manage, product_request.* (REQ20) for accounts
 * with orders.manage.
 * Created after the commit by CreateAdminNotification. Rows older than 90 days are pruned daily (model:prune).
 */
class NotificationService
{
    public const TYPES = ['order.created', 'order.receipt_uploaded', 'order.cancelled_by_customer', 'trader.applied', 'trader.reapplied', 'exchange_rate.stale', 'exchange_rate.rejected', 'email.failed', 'product_request.created'];

    /**
     * @param  array<string, mixed>  $data
     */
    public function notify(string $type, string $subjectType, int $subjectId, array $data = []): AdminNotification
    {
        return AdminNotification::query()->create([
            'type' => $type,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'data' => $data,
        ]);
    }

    /**
     * The notifications this account sees, with its own read_at.
     *
     * @return Builder<AdminNotification>
     */
    public function visibleTo(User $user): Builder
    {
        return AdminNotification::query()
            ->select('admin_notifications.*')
            ->addSelect(['read_at' => DB::table('admin_notification_reads')
                ->select('read_at')
                ->whereColumn('notification_id', 'admin_notifications.id')
                ->where('user_id', $user->id)
                ->limit(1)])
            ->tap(fn (Builder $query) => $this->onlyTypesFor($query, $user));
    }

    /**
     * Newest first; after_id returns only newer ones (the panel polls every 30 seconds).
     *
     * @return array{page: LengthAwarePaginator<int, AdminNotification>, unread_count: int}
     */
    public function list(User $user, ?int $afterId, int $perPage): array
    {
        $page = $this->visibleTo($user)
            ->when($afterId !== null, fn (Builder $query) => $query->where('admin_notifications.id', '>', $afterId))
            ->orderByDesc('admin_notifications.id')
            ->paginate($perPage);

        return ['page' => $page, 'unread_count' => $this->unread($user)->count()];
    }

    /**
     * Not found when it does not exist or the account does not see it. Reading twice is harmless.
     */
    public function markRead(User $user, int $id): void
    {
        $notification = $this->visibleTo($user)->findOrFail($id);

        DB::table('admin_notification_reads')->insertOrIgnore([
            'notification_id' => $notification->id,
            'user_id' => $user->id,
            'read_at' => now(),
        ]);
    }

    public function markAllRead(User $user): void
    {
        $now = now()->toDateTimeString();

        DB::table('admin_notification_reads')->insertUsing(
            ['notification_id', 'user_id', 'read_at'],
            $this->unread($user)->toBase()->select('admin_notifications.id')
                ->selectRaw('? as user_id, ? as read_at', [$user->id, $now]),
        );
    }

    /**
     * @return Builder<AdminNotification>
     */
    private function unread(User $user): Builder
    {
        return AdminNotification::query()
            ->tap(fn (Builder $query) => $this->onlyTypesFor($query, $user))
            ->whereNotExists(fn ($read) => $read->selectRaw('1')
                ->from('admin_notification_reads')
                ->whereColumn('notification_id', 'admin_notifications.id')
                ->where('user_id', $user->id));
    }

    /**
     * trader.* only for traders.manage; exchange_rate.* and email.* only for settings.manage;
     * product_request.* only for orders.manage.
     *
     * @param  Builder<AdminNotification>  $query
     */
    private function onlyTypesFor(Builder $query, User $user): void
    {
        $query
            ->when(! $user->can(Abilities::TRADERS_MANAGE), fn (Builder $query) => $query->where('admin_notifications.type', 'not like', 'trader.%'))
            ->when(! $user->can(Abilities::ORDERS_MANAGE), fn (Builder $query) => $query->where('admin_notifications.type', 'not like', 'product\\_request.%'))
            ->when(! $user->can(Abilities::SETTINGS_MANAGE), fn (Builder $query) => $query
                ->where('admin_notifications.type', 'not like', 'exchange\\_rate.%')
                ->where('admin_notifications.type', 'not like', 'email.%'));
    }
}
