<?php

use App\Enums\ActorType;
use App\Enums\CouponUsageStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\ReceiptStatus;
use App\Events\OrderStatusChanged;
use App\Exceptions\ApiException;
use App\Models\Coupon;
use App\Models\CouponUsage;
use App\Models\Order;
use App\Models\PaymentReceipt;
use App\Models\User;
use App\Services\Orders\OrderStateMachine;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $this->machine = app(OrderStateMachine::class);
    $this->admin = User::factory()->staff()->create();
    $this->customer = User::factory()->customer()->create();
});

function orderIn(OrderStatus $status, array $attributes = []): Order
{
    return Order::factory()->for(test()->customer)->create(['status' => $status, ...$attributes]);
}

/**
 * Runs a transition and returns the STATE_CONFLICT it threw, or fails.
 */
function expectConflict(Closure $transition): ApiException
{
    try {
        $transition();
    } catch (ApiException $exception) {
        expect($exception->errorCode)->toBe('STATE_CONFLICT')->and($exception->httpStatus)->toBe(409);

        return $exception;
    }

    test()->fail('Expected STATE_CONFLICT.');
}

it('confirms a cash order and a ShamCash order, accepting its pending receipt', function () {
    Event::fake([OrderStatusChanged::class]);
    $cod = orderIn(OrderStatus::PendingConfirmation);
    $shamcash = orderIn(OrderStatus::PendingReceiptReview, ['payment_method' => PaymentMethod::Shamcash]);
    $receipt = PaymentReceipt::factory()->for($shamcash)->create(['status' => ReceiptStatus::Pending]);

    expect($this->machine->confirm($cod, $this->admin)->status)->toBe(OrderStatus::Confirmed)
        ->and($this->machine->confirm($shamcash, $this->admin)->status)->toBe(OrderStatus::Confirmed)
        ->and($receipt->fresh())->status->toBe(ReceiptStatus::Accepted)->reviewed_by->toBe($this->admin->id)
        ->and($cod->statusHistory()->sole())
        ->from_status->toBe(OrderStatus::PendingConfirmation)
        ->to_status->toBe(OrderStatus::Confirmed)
        ->actor_type->toBe(ActorType::Admin)
        ->actor_id->toBe($this->admin->id);

    Event::assertDispatchedTimes(OrderStatusChanged::class, 2);
});

it('rejects a pending receipt with its reason', function () {
    $order = orderIn(OrderStatus::PendingReceiptReview, ['payment_method' => PaymentMethod::Shamcash]);
    $receipt = PaymentReceipt::factory()->for($order)->create(['status' => ReceiptStatus::Pending]);

    $this->machine->rejectReceipt($order, $this->admin, 'المبلغ ناقص');

    expect($order->fresh()->status)->toBe(OrderStatus::ReceiptRejected)
        ->and($receipt->fresh())->status->toBe(ReceiptStatus::Rejected)->reject_reason->toBe('المبلغ ناقص')
        ->and($order->statusHistory()->sole()->reason)->toBe('المبلغ ناقص');
});

it('takes a new receipt after a rejection', function () {
    Storage::fake('local');
    $order = orderIn(OrderStatus::ReceiptRejected, ['payment_method' => PaymentMethod::Shamcash]);

    $this->machine->uploadReceipt($order, $this->customer, UploadedFile::fake()->image('r.png', 200, 200));

    expect($order->fresh()->status)->toBe(OrderStatus::PendingReceiptReview)
        ->and($order->receipts()->sole()->status)->toBe(ReceiptStatus::Pending)
        ->and($order->statusHistory()->sole()->actor_type)->toBe(ActorType::Customer);
});

it('advances forward, skipping a step only when confirmed, and never back', function () {
    $order = orderIn(OrderStatus::Confirmed);

    expect(fn () => $this->machine->advance($order, $this->admin, OrderStatus::OutForDelivery))
        ->toThrow(fn (ApiException $e) => expect([$e->errorCode, $e->httpStatus, $e->details])->toBe(['CONFIRMATION_REQUIRED', 409, ['skipped' => ['PREPARING']]]));
    expect($order->fresh()->status)->toBe(OrderStatus::Confirmed);

    expect($this->machine->advance($order, $this->admin, OrderStatus::OutForDelivery, confirmed: true)->status)->toBe(OrderStatus::OutForDelivery);

    expectConflict(fn () => $this->machine->advance($order, $this->admin, OrderStatus::Preparing));
    expectConflict(fn () => $this->machine->advance($order, $this->admin, OrderStatus::OutForDelivery));

    expect($this->machine->advance($order, $this->admin, OrderStatus::Delivered)->status)->toBe(OrderStatus::Delivered);
});

it('cancels and returns the coupon use', function () {
    $coupon = Coupon::factory()->create(['uses_count' => 1]);
    $order = orderIn(OrderStatus::PendingConfirmation, ['coupon_id' => $coupon->id, 'coupon_code' => $coupon->code]);
    $usage = CouponUsage::factory()->create(['coupon_id' => $coupon->id, 'user_id' => $this->customer->id, 'order_id' => $order->id, 'status' => CouponUsageStatus::Active]);

    $cancelled = $this->machine->cancel($order, ActorType::Customer, $this->customer, 'غيرت رأيي');

    expect($cancelled)
        ->status->toBe(OrderStatus::Cancelled)
        ->cancelled_by->toBe('customer')
        ->cancel_reason->toBe('غيرت رأيي')
        ->is_fraud->toBeFalse()
        ->and($coupon->fresh()->uses_count)->toBe(0)
        ->and($usage->fresh()->status)->toBe(CouponUsageStatus::Returned);
});

it('lets the panel cancel a confirmed order as fraud', function () {
    $order = orderIn(OrderStatus::OutForDelivery);

    expect($this->machine->cancel($order, ActorType::Admin, $this->admin, 'احتيال', fraud: true))
        ->status->toBe(OrderStatus::Cancelled)
        ->cancelled_by->toBe('admin')
        ->is_fraud->toBeTrue();
});

it('refuses each transition from a status it does not start from', function (OrderStatus $status, Closure $transition) {
    Event::fake([OrderStatusChanged::class]);
    $order = orderIn($status);

    $conflict = expectConflict(fn () => $transition($this->machine, $order, $this->admin, $this->customer));

    expect($conflict->details['current_status'])->toBe($status->value)
        ->and($order->fresh()->status)->toBe($status)
        ->and($order->statusHistory()->count())->toBe(0);
    Event::assertNotDispatched(OrderStatusChanged::class);
})->with([
    'confirm a confirmed order' => [OrderStatus::Confirmed, fn ($machine, $order, $admin) => $machine->confirm($order, $admin)],
    'confirm a rejected receipt' => [OrderStatus::ReceiptRejected, fn ($machine, $order, $admin) => $machine->confirm($order, $admin)],
    'reject the receipt of a cash order' => [OrderStatus::PendingConfirmation, fn ($machine, $order, $admin) => $machine->rejectReceipt($order, $admin, 'x')],
    'advance an unconfirmed order' => [OrderStatus::PendingConfirmation, fn ($machine, $order, $admin) => $machine->advance($order, $admin, OrderStatus::Preparing)],
    'advance to confirmed' => [OrderStatus::Confirmed, fn ($machine, $order, $admin) => $machine->advance($order, $admin, OrderStatus::Confirmed)],
    'customer cancels a confirmed order' => [OrderStatus::Confirmed, fn ($machine, $order, $admin, $customer) => $machine->cancel($order, ActorType::Customer, $customer, 'x')],
    'customer cancels a preparing order' => [OrderStatus::Preparing, fn ($machine, $order, $admin, $customer) => $machine->cancel($order, ActorType::Customer, $customer, 'x')],
    'panel cancels a delivered order' => [OrderStatus::Delivered, fn ($machine, $order, $admin) => $machine->cancel($order, ActorType::Admin, $admin, 'x')],
    'panel cancels a cancelled order' => [OrderStatus::Cancelled, fn ($machine, $order, $admin) => $machine->cancel($order, ActorType::Admin, $admin, 'x')],
]);

it('lets only the first of two confirmations through', function () {
    $order = orderIn(OrderStatus::PendingConfirmation);
    $stale = Order::find($order->id);

    $this->machine->confirm($order, $this->admin);
    $conflict = expectConflict(fn () => $this->machine->confirm($stale, User::factory()->staff()->create()));

    expect($conflict->details)->toMatchArray(['current_status' => 'CONFIRMED', 'changed_by' => 'admin'])
        ->and($conflict->details['changed_at'])->not->toBeNull()
        ->and($order->statusHistory()->count())->toBe(1);
});

it('sends the status event once, after the commit', function () {
    Event::fake([OrderStatusChanged::class]);
    $order = orderIn(OrderStatus::PendingConfirmation);

    $this->machine->cancel($order, ActorType::Customer, $this->customer, 'سبب');

    Event::assertDispatchedTimes(OrderStatusChanged::class, 1);
    Event::assertDispatched(OrderStatusChanged::class, fn (OrderStatusChanged $event) => $event->from === OrderStatus::PendingConfirmation
        && $event->to === OrderStatus::Cancelled
        && $event->actorType === ActorType::Customer
        && $event->reason === 'سبب');
});
