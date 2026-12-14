<?php

namespace App\Services\Orders;

use App\Enums\ActorType;
use App\Enums\AuditType;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\ReceiptStatus;
use App\Events\OrderStatusChanged;
use App\Exceptions\ApiException;
use App\Models\Order;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Catalog\StockService;
use App\Services\CouponService;
use App\Services\Media\PrivateFileService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Every order transition, with its effects. A transition is one conditional update
 * (`WHERE status IN (:from)`), never a read then a write: when no row changes, someone else got
 * there first and it is 409 STATE_CONFLICT with the current status. The update, its effects and
 * the history row share one transaction; OrderStatusChanged goes out after the commit. Panel and
 * system transitions are audited (type=order) in the same transaction; the customer's are not.
 */
class OrderStateMachine
{
    /** The customer may cancel in these statuses only. */
    public const CUSTOMER_CANCELLABLE = [OrderStatus::PendingReceiptReview, OrderStatus::ReceiptRejected, OrderStatus::PendingConfirmation];

    /** The delivery steps, in order; advance() moves forward only, and skips a step only with confirm. */
    public const DELIVERY_STEPS = [OrderStatus::Confirmed, OrderStatus::Preparing, OrderStatus::OutForDelivery, OrderStatus::Delivered];

    public function __construct(
        private readonly StockService $stock,
        private readonly CouponService $coupons,
        private readonly PrivateFileService $files,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Confirms a cash order, or a ShamCash order whose pending receipt becomes accepted. The items
     * come off the stock of tracked variants; one short is 409 OUT_OF_STOCK and nothing changes.
     */
    public function confirm(Order $order, User $admin): Order
    {
        return $this->transition($order, [OrderStatus::PendingReceiptReview, OrderStatus::PendingConfirmation], OrderStatus::Confirmed, ActorType::Admin, $admin, null, function (Order $order) use ($admin): void {
            $this->stock->take($order);
            $order->receipts()->where('status', ReceiptStatus::Pending)->update([
                'status' => ReceiptStatus::Accepted, 'reviewed_by' => $admin->id, 'reviewed_at' => now(),
            ]);
        });
    }

    public function rejectReceipt(Order $order, User $admin, string $reason): Order
    {
        return $this->transition($order, [OrderStatus::PendingReceiptReview], OrderStatus::ReceiptRejected, ActorType::Admin, $admin, $reason, function (Order $order) use ($admin, $reason): void {
            $order->receipts()->where('status', ReceiptStatus::Pending)->update([
                'status' => ReceiptStatus::Rejected, 'reject_reason' => $reason, 'reviewed_by' => $admin->id, 'reviewed_at' => now(),
            ]);
        });
    }

    /**
     * A new receipt after a rejected one. The file is deleted when the order is in another status.
     */
    public function uploadReceipt(Order $order, User $customer, UploadedFile $file): Order
    {
        $path = $this->files->storeReceipt($customer, $file);

        try {
            return $this->transition($order, [OrderStatus::ReceiptRejected], OrderStatus::PendingReceiptReview, ActorType::Customer, $customer, null, function (Order $order) use ($path): void {
                $order->receipts()->create(['path' => $path, 'status' => ReceiptStatus::Pending]);
            });
        } catch (Throwable $exception) {
            Storage::disk('local')->delete($path);

            throw $exception;
        }
    }

    /**
     * Moves a confirmed order forward in the delivery steps; going back or staying is
     * STATE_CONFLICT. Skipping a step (CONFIRMED straight to DELIVERED, say) is easy to do by
     * mistake and sends the customer emails that cannot be taken back, so it needs $confirmed:
     * without it, 409 CONFIRMATION_REQUIRED with details.skipped.
     */
    public function advance(Order $order, User $admin, OrderStatus $to, bool $confirmed = false): Order
    {
        $index = array_search($to, self::DELIVERY_STEPS, true);
        $from = $index === false || $index === 0 ? [] : array_slice(self::DELIVERY_STEPS, 0, $index);
        $current = array_search($order->status, self::DELIVERY_STEPS, true);

        if (! $confirmed && $index !== false && $current !== false && $index > $current + 1) {
            throw ApiException::make('CONFIRMATION_REQUIRED', 409, [
                'skipped' => array_map(fn (OrderStatus $status) => $status->value, array_slice(self::DELIVERY_STEPS, $current + 1, $index - $current - 1)),
            ]);
        }

        return $this->transition($order, $from, $to, ActorType::Admin, $admin);
    }

    /**
     * Takes an order back to the delivery step it came from (after a mistaken advance), the owner
     * only, with a reason. Only PREPARING, OUT_FOR_DELIVERY and DELIVERED go back, never past
     * CONFIRMED and never out of CANCELLED. No email: the history and the audit keep the record.
     */
    public function revert(Order $order, User $owner, string $reason): Order
    {
        $target = $this->revertTarget($order);

        if ($target === null) {
            throw $this->conflict($order);
        }

        return $this->transition($order, [$order->status], $target, ActorType::Admin, $owner, $reason, revert: true);
    }

    /**
     * The status revert() would go back to: the one the order had before its current delivery
     * step, as the history records it; null when the order cannot go back. A list loads it with
     * the orders as revert_from_status (AdminOrderService::listQuery), saving a query per row.
     */
    public function revertTarget(Order $order): ?OrderStatus
    {
        if (! in_array($order->status, [OrderStatus::Preparing, OrderStatus::OutForDelivery, OrderStatus::Delivered], true)) {
            return null;
        }

        $from = array_key_exists('revert_from_status', $order->getAttributes())
            ? OrderStatus::tryFrom((string) $order->getAttribute('revert_from_status'))
            : $order->statusHistory()->reorder()->where('to_status', $order->status)->latest('id')->value('from_status');

        return in_array($from, [OrderStatus::Confirmed, OrderStatus::Preparing, OrderStatus::OutForDelivery], true) ? $from : null;
    }

    /**
     * Cancels the order and returns its coupon use. The customer may cancel before confirmation
     * only; the panel may cancel any order that is not delivered or cancelled, and mark it as fraud.
     */
    public function cancel(Order $order, ActorType $actorType, User $actor, string $reason, bool $fraud = false): Order
    {
        $from = $actorType === ActorType::Customer
            ? self::CUSTOMER_CANCELLABLE
            : array_values(array_filter(OrderStatus::cases(), fn (OrderStatus $status) => ! in_array($status, [OrderStatus::Delivered, OrderStatus::Cancelled], true)));

        $attributes = [
            'cancelled_by' => $actorType === ActorType::Customer ? 'customer' : 'admin',
            'cancel_reason' => $reason,
            ...($actorType === ActorType::Admin && $fraud ? ['is_fraud' => true] : []),
        ];

        return $this->transition($order, $from, OrderStatus::Cancelled, $actorType, $actor, $reason, function (Order $order): void {
            $this->coupons->release($order);
            // A confirmed order gives its stock back (REQ11).
            $this->stock->restore($order);
        }, $attributes);
    }

    /**
     * For the panel: a cancelled ShamCash order whose receipt was not rejected (accepted, or still
     * pending review when it was cancelled). The customer has probably paid, so the store should
     * check the transfer and refund it. Wider than needsRefundNotice, which promises the customer
     * a refund only once a receipt was accepted.
     */
    public static function refundDue(Order $order): bool
    {
        return $order->status === OrderStatus::Cancelled
            && $order->payment_method === PaymentMethod::Shamcash
            && $order->receipts->contains(fn ($receipt) => in_array($receipt->status, [ReceiptStatus::Accepted, ReceiptStatus::Pending], true));
    }

    /**
     * Whether the order shows the "we will contact you for a refund" line: cancelled, paid by
     * ShamCash, with an accepted receipt.
     */
    public static function needsRefundNotice(Order $order): bool
    {
        return $order->status === OrderStatus::Cancelled
            && $order->payment_method === PaymentMethod::Shamcash
            && $order->receipts->contains('status', ReceiptStatus::Accepted);
    }

    /**
     * @param  list<OrderStatus>  $from
     * @param  (callable(Order): void)|null  $effects
     * @param  array<string, mixed>  $attributes  more order columns to set with the status
     */
    private function transition(Order $order, array $from, OrderStatus $to, ActorType $actorType, User $actor, ?string $reason = null, ?callable $effects = null, array $attributes = [], bool $revert = false): Order
    {
        DB::transaction(function () use ($order, $from, $to, $actorType, $actor, $reason, $effects, $attributes, $revert): void {
            // Locks the row so the history records the status this update actually replaced.
            $previous = Order::query()->whereKey($order->id)->lockForUpdate()->value('status');
            $changed = $from === [] ? 0 : Order::query()
                ->whereKey($order->id)
                ->whereIn('status', array_map(fn (OrderStatus $status) => $status->value, $from))
                ->update(['status' => $to->value, ...$attributes, 'updated_at' => now()]);

            if ($changed === 0) {
                throw $this->conflict($order);
            }

            $order->refresh();
            $fromStatus = $previous;

            if ($effects !== null) {
                $effects($order);
            }

            $order->statusHistory()->create([
                'from_status' => $fromStatus,
                'to_status' => $to,
                'reason' => $reason,
                'actor_type' => $actorType,
                'actor_id' => $actor->id,
            ]);

            if ($actorType !== ActorType::Customer) {
                $this->audit->log(AuditType::Order, $revert ? 'order.revert' : self::auditAction($to), $order, ['status' => $fromStatus?->value], [
                    'status' => $to->value,
                    ...($reason !== null && ! array_key_exists('cancel_reason', $attributes) ? ['reason' => $reason] : []),
                    ...$attributes,
                ]);
            }

            OrderStatusChanged::dispatch($order, $fromStatus, $to, $actorType, $reason, $revert);
        });

        return $order->refresh()->load(['items', 'receipts', 'statusHistory']);
    }

    private static function auditAction(OrderStatus $to): string
    {
        return match ($to) {
            OrderStatus::Confirmed => 'order.confirm',
            OrderStatus::ReceiptRejected => 'order.reject_receipt',
            OrderStatus::Cancelled => 'order.cancel',
            default => 'order.advance',
        };
    }

    private function conflict(Order $order): ApiException
    {
        $last = $order->statusHistory()->reorder()->latest('id')->first();

        return ApiException::make('STATE_CONFLICT', 409, [
            'current_status' => Order::query()->whereKey($order->id)->value('status')?->value,
            'changed_by' => $last?->actor_type->value,
            'changed_at' => $last?->created_at?->toIso8601ZuluString(),
        ]);
    }
}
