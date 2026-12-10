<?php

use App\Enums\ActorType;
use App\Enums\OrderStatus;
use App\Enums\TraderStatus;
use App\Events\OrderPlaced;
use App\Events\OrderStatusChanged;
use App\Events\TraderApplied;
use App\Models\AdminNotification;
use App\Models\Order;
use App\Models\TraderProfile;
use App\Models\User;
use Illuminate\Support\Facades\Mail;

beforeEach(function () {
    // The events also queue emails; without a render URL they would fail and add email.failed.
    Mail::fake();
    $this->withHeader('Accept-Language', '');
    $this->owner = User::factory()->owner()->create();
    $this->staff = User::factory()->staff()->create();
});

function notificationsAs(User $user): void
{
    app('auth')->forgetGuards();
    test()->withToken($user->createToken('admin', ['admin'])->plainTextToken);
}

it('notifies a new order once, with its number, customer and total', function () {
    $order = Order::factory()->create(['customer_name' => 'سامر', 'total' => '250.00']);

    OrderPlaced::dispatch($order);

    notificationsAs($this->staff);
    $this->getJson(route('admin.notifications.index'))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.type', 'order.created')
        ->assertJsonPath('data.0.subject_type', 'order')
        ->assertJsonPath('data.0.subject_id', $order->id)
        ->assertJsonPath('data.0.data.number', $order->number)
        ->assertJsonPath('data.0.data.customer_name', 'سامر')
        ->assertJsonPath('data.0.data.total', '250.00')
        ->assertJsonPath('data.0.read_at', null)
        ->assertJsonPath('meta.unread_count', 1);
});

it('notifies a receipt uploaded again and a cancellation by the customer only', function () {
    $order = Order::factory()->create();

    OrderStatusChanged::dispatch($order, OrderStatus::ReceiptRejected, OrderStatus::PendingReceiptReview, ActorType::Customer);
    OrderStatusChanged::dispatch($order, OrderStatus::PendingConfirmation, OrderStatus::Cancelled, ActorType::Customer);
    OrderStatusChanged::dispatch($order, OrderStatus::PendingConfirmation, OrderStatus::Cancelled, ActorType::Admin);
    OrderStatusChanged::dispatch($order, OrderStatus::PendingConfirmation, OrderStatus::Confirmed, ActorType::Admin);

    expect(AdminNotification::query()->orderBy('id')->pluck('type')->all())->toBe(['order.receipt_uploaded', 'order.cancelled_by_customer']);
});

it('notifies a customer cancelling from the store', function () {
    $customer = User::factory()->customer()->create();
    $order = Order::factory()->for($customer)->create(['status' => OrderStatus::PendingConfirmation]);

    $this->withToken($customer->createToken('store', ['store'])->plainTextToken)
        ->postJson(route('store.orders.cancel', $order->number), ['reason' => 'غيرت رأيي'])
        ->assertOk();

    expect(AdminNotification::query()->sole()->type)->toBe('order.cancelled_by_customer');
});

it('notifies trader applications to those who manage traders only', function () {
    $profile = TraderProfile::factory()->status(TraderStatus::Pending)->create(['shop_name' => 'محل النور']);
    TraderApplied::dispatch($profile, false);
    TraderApplied::dispatch($profile, true);
    OrderPlaced::dispatch(Order::factory()->create());

    notificationsAs($this->owner);
    $this->getJson(route('admin.notifications.index'))
        ->assertJsonPath('data.*.type', ['order.created', 'trader.reapplied', 'trader.applied'])
        ->assertJsonPath('data.2.subject_id', $profile->user_id)
        ->assertJsonPath('data.2.data.shop_name', 'محل النور')
        ->assertJsonPath('meta.unread_count', 3);

    notificationsAs($this->staff);
    $this->getJson(route('admin.notifications.index'))
        ->assertJsonPath('data.*.type', ['order.created'])
        ->assertJsonPath('meta.unread_count', 1);
});

it('keeps the read state per account', function () {
    $notification = AdminNotification::factory()->create();

    notificationsAs($this->owner);
    $this->postJson(route('admin.notifications.read', $notification->id))->assertNoContent();
    $this->postJson(route('admin.notifications.read', $notification->id))->assertNoContent();
    $this->getJson(route('admin.notifications.index'))
        ->assertJsonPath('data.0.read_at', fn ($at) => $at !== null)
        ->assertJsonPath('meta.unread_count', 0);

    notificationsAs($this->staff);
    $this->getJson(route('admin.notifications.index'))
        ->assertJsonPath('data.0.read_at', null)
        ->assertJsonPath('meta.unread_count', 1);
});

it('returns only newer notifications after an id, with the full unread count', function () {
    [$old, $new] = AdminNotification::factory()->count(2)->create();

    notificationsAs($this->staff);
    $this->getJson(route('admin.notifications.index', ['after_id' => $old->id]))
        ->assertJsonPath('data.*.id', [$new->id])
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('meta.unread_count', 2);
});

it('marks everything the account sees as read', function () {
    AdminNotification::factory()->count(3)->create();
    $trader = AdminNotification::factory()->create(['type' => 'trader.applied', 'subject_type' => 'trader']);

    notificationsAs($this->staff);
    $this->postJson(route('admin.notifications.read', AdminNotification::query()->value('id')))->assertNoContent();
    $this->postJson(route('admin.notifications.read-all'))->assertNoContent();
    $this->getJson(route('admin.notifications.index'))->assertJsonPath('meta.unread_count', 0);

    expect($trader->reads()->count())->toBe(0);
    notificationsAs($this->owner);
    $this->getJson(route('admin.notifications.index'))->assertJsonPath('meta.unread_count', 4);
});

it('does not find a notification the account cannot see', function () {
    $trader = AdminNotification::factory()->create(['type' => 'trader.applied', 'subject_type' => 'trader']);

    notificationsAs($this->staff);
    $this->postJson(route('admin.notifications.read', $trader->id))->assertNotFound();
    $this->postJson(route('admin.notifications.read', 999999))->assertNotFound();
});

it('refuses a store token', function () {
    $this->withToken(User::factory()->customer()->create()->createToken('store', ['store'])->plainTextToken)
        ->getJson(route('admin.notifications.index'))
        ->assertForbidden();
});
