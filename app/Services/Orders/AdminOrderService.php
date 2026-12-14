<?php

namespace App\Services\Orders;

use App\Auth\Abilities;
use App\Enums\ActorType;
use App\Enums\AuditType;
use App\Enums\OrderStatus;
use App\Enums\UserStatus;
use App\Exceptions\ApiException;
use App\Models\Order;
use App\Models\OrderNote;
use App\Models\OrderStatusHistory;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\UserBlockService;
use App\Support\Phone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The panel's side of orders: the filtered list, the actions a user may take on an order, the
 * cancellation with fraud and blocking, and internal notes. Transitions go through OrderStateMachine.
 */
class AdminOrderService
{
    public const TIMEZONE = 'Asia/Damascus';

    public function __construct(
        private readonly OrderStateMachine $machine,
        private readonly UserBlockService $blocks,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Newest first. from/to are Damascus dates on submitted_at; q is an exact order number when it
     * starts with SL-, otherwise part of the customer's name or phone. Each row carries what its
     * available_actions need without a query per row: the customer, and the status revert would
     * go back to (revert_from_status).
     *
     * @param  array{status?: list<string>, type?: string, payment_method?: string, governorate_id?: int, user_id?: int, from?: string, to?: string, q?: string}  $filters
     * @return Builder<Order>
     */
    public function listQuery(array $filters): Builder
    {
        return $this->filtered($filters)
            ->when(isset($filters['status']), fn ($query) => $query->whereIn('status', $filters['status']))
            ->with('user:id,status')
            ->select('orders.*')
            ->addSelect(['revert_from_status' => OrderStatusHistory::query()
                ->select('from_status')
                ->whereColumn('order_status_history.order_id', 'orders.id')
                ->whereColumn('order_status_history.to_status', 'orders.status')
                ->latest('id')
                ->limit(1),
            ])
            ->latest('submitted_at')
            ->latest('id');
    }

    /**
     * How many orders of each status match the same search and filters, status itself aside: the
     * counts on the list's status tabs. Every status is present, zero included.
     *
     * @param  array{type?: string, payment_method?: string, governorate_id?: int, user_id?: int, from?: string, to?: string, q?: string}  $filters
     * @return array<string, int>
     */
    public function statusCounts(array $filters): array
    {
        $counts = $this->filtered($filters)
            ->toBase()
            ->selectRaw('status, COUNT(*) as orders')
            ->groupBy('status')
            ->pluck('orders', 'status');

        return collect(OrderStatus::cases())
            ->mapWithKeys(fn (OrderStatus $status) => [$status->value => (int) ($counts[$status->value] ?? 0)])
            ->all();
    }

    /**
     * Every list filter except status.
     *
     * @param  array<string, mixed>  $filters
     * @return Builder<Order>
     */
    private function filtered(array $filters): Builder
    {
        return Order::query()
            ->when(isset($filters['type']), fn ($query) => $query->where('type', $filters['type']))
            ->when(isset($filters['payment_method']), fn ($query) => $query->where('payment_method', $filters['payment_method']))
            ->when(isset($filters['governorate_id']), fn ($query) => $query->where('governorate_id', $filters['governorate_id']))
            ->when(isset($filters['user_id']), fn ($query) => $query->where('user_id', $filters['user_id']))
            ->when(isset($filters['from']), fn ($query) => $query->where('submitted_at', '>=', Carbon::parse($filters['from'], self::TIMEZONE)->startOfDay()->utc()))
            ->when(isset($filters['to']), fn ($query) => $query->where('submitted_at', '<=', Carbon::parse($filters['to'], self::TIMEZONE)->endOfDay()->utc()))
            ->when(filled($filters['q'] ?? null), function ($query) use ($filters): void {
                $q = trim($filters['q']);

                if (str_starts_with(mb_strtoupper($q), 'SL-')) {
                    $query->where('number', mb_strtoupper($q));

                    return;
                }

                $query->where(function ($match) use ($q): void {
                    $match->where('customer_name', 'like', '%'.$q.'%');

                    if (preg_match('/^[\d\s+\-().]{3,}$/', $q) === 1) {
                        $match->orWhere('customer_phone', 'like', '%'.ltrim(Phone::normalize($q), '+').'%')
                            ->orWhere('customer_phone', 'like', '%'.preg_replace('/\D/', '', $q).'%');
                    }
                });
            });
    }

    /**
     * Cancels from the panel, optionally as fraud and blocking the customer in the same transaction.
     * The caller has already checked customers.block when $block is set.
     */
    public function cancel(Order $order, User $admin, string $reason, bool $fraud, bool $block): Order
    {
        return DB::transaction(function () use ($order, $admin, $reason, $fraud, $block): Order {
            $order = $this->machine->cancel($order, ActorType::Admin, $admin, $reason, $fraud);

            if ($block && ! $order->user->isBlocked()) {
                $this->blocks->block($order->user, $reason, $admin);
            }

            return $order;
        });
    }

    /**
     * Takes the fraud mark off an order marked by mistake (the owner, orders.revert). The customer's
     * block, if any, stays: it has its own action. Audited; no timeline line, since the timeline is
     * the status history the customer sees too. 409 STATE_CONFLICT when the order is not marked.
     */
    public function unmarkFraud(Order $order, User $owner): Order
    {
        return DB::transaction(function () use ($order): Order {
            $changed = Order::query()->whereKey($order->id)->where('is_fraud', true)->update(['is_fraud' => false]);

            if ($changed === 0) {
                throw ApiException::make('STATE_CONFLICT', 409, ['current_status' => $order->status->value]);
            }

            $order->refresh();
            $this->audit->log(AuditType::Order, 'order.fraud_removed', $order, ['is_fraud' => true], ['is_fraud' => false]);

            return $order;
        });
    }

    public function addNote(Order $order, User $admin, string $body): OrderNote
    {
        return DB::transaction(function () use ($order, $admin, $body): OrderNote {
            $note = $order->notes()->create(['user_id' => $admin->id, 'body' => $body]);
            $this->audit->log(AuditType::Order, 'order.note_added', $order, null, ['note_id' => $note->id, 'body' => $body]);

            return $note->load('user');
        });
    }

    /**
     * @return list<string> among confirm, reject_receipt, advance, revert, cancel, block_customer, unmark_fraud
     */
    public function availableActions(Order $order, User $viewer): array
    {
        $status = $order->status;
        $actions = [];

        if (in_array($status, [OrderStatus::PendingReceiptReview, OrderStatus::PendingConfirmation], true)) {
            $actions[] = 'confirm';
        }

        if ($status === OrderStatus::PendingReceiptReview) {
            $actions[] = 'reject_receipt';
        }

        if ($this->advanceTo($order) !== []) {
            $actions[] = 'advance';
        }

        if ($viewer->can(Abilities::ORDERS_REVERT) && $this->machine->revertTarget($order) !== null) {
            $actions[] = 'revert';
        }

        if (! in_array($status, [OrderStatus::Delivered, OrderStatus::Cancelled], true)) {
            $actions[] = 'cancel';
        }

        if (! $order->user->isBlocked() && $viewer->can(Abilities::CUSTOMERS_BLOCK)) {
            $actions[] = 'block_customer';
        }

        if ($order->is_fraud && $viewer->can(Abilities::ORDERS_REVERT)) {
            $actions[] = 'unmark_fraud';
        }

        return $actions;
    }

    /**
     * The delivery steps after the current one, for a confirmed order not yet delivered.
     *
     * @return list<OrderStatus>
     */
    public function advanceTo(Order $order): array
    {
        $index = array_search($order->status, OrderStateMachine::DELIVERY_STEPS, true);

        return $index === false ? [] : array_slice(OrderStateMachine::DELIVERY_STEPS, $index + 1);
    }

    /**
     * Whether a blocked account has the order's phone (the customer's own included).
     */
    public function phoneMatchesBlocked(Order $order): bool
    {
        return User::query()->where('phone', $order->customer_phone)->where('status', UserStatus::Blocked)->exists();
    }
}
