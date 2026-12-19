<?php

use App\Enums\ActorType;
use App\Enums\EmailEvent;
use App\Enums\EmailStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\ReceiptStatus;
use App\Enums\TraderStatus;
use App\Events\OrderPlaced;
use App\Events\OrderStatusChanged;
use App\Events\TraderApplied;
use App\Events\TraderStatusChanged;
use App\Mail\TransactionalEmail;
use App\Models\EmailLog;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PaymentReceipt;
use App\Models\TraderProfile;
use App\Models\User;
use App\Services\Mail\EmailRenderer;
use App\Services\Mail\MailService;
use App\Services\SettingsService;
use App\Services\StaffService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

beforeEach(function () {
    config(['smartlife.mail_render.url' => 'https://store.test/api/emails/render', 'smartlife.mail_render.secret' => 'render-secret']);
    app(SettingsService::class)->set(SettingsService::STORE, ['name_ar' => 'سمارت لايف', 'phone' => '+963944000111']);
    $this->customer = User::factory()->customer()->create(['name' => 'سامر', 'locale' => 'ar']);
    $this->order = Order::factory()->for($this->customer)->create([
        'subtotal' => '1400.00', 'discount_total' => '150.00', 'total' => '1250.00', 'coupon_code' => 'SAVE10', 'payment_method' => PaymentMethod::Cod,
    ]);
    OrderItem::factory()->create(['order_id' => $this->order->id, 'product_name_ar' => 'آيفون', 'product_name_en' => 'iPhone', 'unit_price' => '700.00', 'qty' => 2, 'line_total' => '1400.00']);
});

/**
 * The one TransactionalEmail queued for the event.
 */
function queuedEmail(EmailEvent $event): TransactionalEmail
{
    $mails = Mail::queued(TransactionalEmail::class, fn (TransactionalEmail $mail) => $mail->event === $event);
    expect($mails)->toHaveCount(1);

    return $mails->first();
}

describe('the fifteen emails', function () {
    beforeEach(fn () => Mail::fake());

    it('sends the order placed email with its lines, totals and link', function () {
        OrderPlaced::dispatch($this->order);

        $mail = queuedEmail(EmailEvent::OrderPlaced);
        expect($mail->to[0]['address'])->toBe($this->customer->email)
            ->and($mail->emailLocale)->toBe('ar')
            ->and($mail->data['recipient']['name'])->toBe('سامر')
            ->and($mail->data['order']['number'])->toBe($this->order->number)
            ->and($mail->data['order']['items'][0])->toMatchArray(['name' => 'آيفون', 'qty' => 2, 'unit_price' => '700.00', 'line_total_display' => '1,400.00 $'])
            ->and($mail->data['order']['discount_total_display'])->toBe('150.00 $')
            ->and($mail->data['order']['total_display'])->toBe('1,250.00 $')
            ->and($mail->data['order']['payment_method'])->toBe('cod')
            ->and($mail->data['links']['order'])->toBe(config('smartlife.store_url').'/ar/account/orders/'.$this->order->number)
            ->and(json_encode($mail->data))->not->toContain('wholesale_price');
    });

    it('gives every amount of the order in pounds at its rate, without the rate (REQ16)', function () {
        $this->order->update(['exchange_rate' => '155.00', 'delivery_fee' => '5.00', 'total' => '1255.00']);

        OrderPlaced::dispatch($this->order);

        $order = queuedEmail(EmailEvent::OrderPlaced)->data['order'];
        expect($order['items'][0])->toMatchArray([
            'unit_price_syp' => '108500', 'unit_price_syp_display' => '108,500 ل.س',
            'line_total_syp' => '217000', 'line_total_syp_display' => '217,000 ل.س',
        ])
            ->and($order)->toMatchArray([
                'subtotal_syp' => '217000', 'subtotal_syp_display' => '217,000 ل.س',
                'discount_total_syp' => '23250', 'discount_total_syp_display' => '23,250 ل.س',
                'delivery_fee_syp' => '780', 'delivery_fee_syp_display' => '780 ل.س',
                'total_syp' => '194530', 'total_syp_display' => '194,530 ل.س',
            ])
            ->and($order)->not->toHaveKey('exchange_rate')
            ->and(json_encode(queuedEmail(EmailEvent::OrderPlaced)->data))->not->toContain('155.00');
    });

    it('gives null pounds for an order placed before the first rate (REQ16)', function () {
        OrderPlaced::dispatch($this->order);

        $order = queuedEmail(EmailEvent::OrderPlaced)->data['order'];
        expect($order['items'][0]['line_total_syp_display'])->toBeNull()
            ->and($order['subtotal_syp_display'])->toBeNull()
            ->and($order['total_syp_display'])->toBeNull();
    });

    it('sends each order status email', function (OrderStatus $from, OrderStatus $to, ActorType $actor, EmailEvent $event) {
        OrderStatusChanged::dispatch($this->order, $from, $to, $actor, 'سبب');

        $mail = queuedEmail($event);
        expect($mail->to[0]['address'])->toBe($this->customer->email)
            ->and($mail->data['order']['number'])->toBe($this->order->number);
        Mail::assertQueuedCount(1);
    })->with([
        'receipt rejected' => [OrderStatus::PendingReceiptReview, OrderStatus::ReceiptRejected, ActorType::Admin, EmailEvent::OrderReceiptRejected],
        'confirmed' => [OrderStatus::PendingConfirmation, OrderStatus::Confirmed, ActorType::Admin, EmailEvent::OrderConfirmed],
        'preparing' => [OrderStatus::Confirmed, OrderStatus::Preparing, ActorType::Admin, EmailEvent::OrderPreparing],
        'out for delivery' => [OrderStatus::Preparing, OrderStatus::OutForDelivery, ActorType::Admin, EmailEvent::OrderOutForDelivery],
        'delivered' => [OrderStatus::OutForDelivery, OrderStatus::Delivered, ActorType::Admin, EmailEvent::OrderDelivered],
        'cancelled by the admin' => [OrderStatus::PendingConfirmation, OrderStatus::Cancelled, ActorType::Admin, EmailEvent::OrderCancelledByAdmin],
        'cancelled by the customer' => [OrderStatus::PendingConfirmation, OrderStatus::Cancelled, ActorType::Customer, EmailEvent::OrderCancelledByCustomer],
    ]);

    it('gives the rejection reason, the store phone and the warranty link', function () {
        OrderStatusChanged::dispatch($this->order, OrderStatus::PendingReceiptReview, OrderStatus::ReceiptRejected, ActorType::Admin, 'الإيصال غير واضح');
        OrderStatusChanged::dispatch($this->order, OrderStatus::Preparing, OrderStatus::OutForDelivery, ActorType::Admin);
        OrderStatusChanged::dispatch($this->order, OrderStatus::OutForDelivery, OrderStatus::Delivered, ActorType::Admin);

        expect(queuedEmail(EmailEvent::OrderReceiptRejected)->data['reason'])->toBe('الإيصال غير واضح')
            ->and(queuedEmail(EmailEvent::OrderOutForDelivery)->data['store']['phone'])->toBe('+963944000111')
            ->and(queuedEmail(EmailEvent::OrderDelivered)->data['links']['warranty'])->toBe(config('smartlife.store_url').'/ar/pages/warranty');
    });

    it('promises a refund only for a cancelled ShamCash order with an accepted receipt', function (PaymentMethod $method, ?ReceiptStatus $receipt, bool $refund) {
        $this->order->update(['payment_method' => $method, 'status' => OrderStatus::Cancelled]);
        if ($receipt !== null) {
            PaymentReceipt::factory()->create(['order_id' => $this->order->id, 'status' => $receipt]);
        }

        OrderStatusChanged::dispatch($this->order->fresh(), OrderStatus::Confirmed, OrderStatus::Cancelled, ActorType::Admin, 'نفد المخزون');

        expect(queuedEmail(EmailEvent::OrderCancelledByAdmin)->data)->toMatchArray(['reason' => 'نفد المخزون', 'refund_notice' => $refund]);
    })->with([
        'ShamCash, receipt accepted' => [PaymentMethod::Shamcash, ReceiptStatus::Accepted, true],
        'ShamCash, receipt rejected' => [PaymentMethod::Shamcash, ReceiptStatus::Rejected, false],
        'cash on delivery' => [PaymentMethod::Cod, null, false],
    ]);

    it('sends each trader email', function (?TraderStatus $from, TraderStatus $to, EmailEvent $event) {
        $profile = TraderProfile::factory()->for($this->customer)->create(['shop_name' => 'محل النور']);

        TraderStatusChanged::dispatch($profile, $from, $to, 'السجل ناقص');

        $mail = queuedEmail($event);
        expect($mail->to[0]['address'])->toBe($this->customer->email)
            ->and($mail->data['trader']['shop_name'])->toBe('محل النور')
            ->and($mail->data['reason'])->toBe('السجل ناقص')
            ->and($mail->data['links']['trader_account'])->toBe(config('smartlife.store_url').'/ar/account/trader');
    })->with([
        'approved' => [TraderStatus::Pending, TraderStatus::Approved, EmailEvent::TraderApproved],
        'converted by hand' => [null, TraderStatus::Approved, EmailEvent::TraderApproved],
        'rejected' => [TraderStatus::Pending, TraderStatus::Rejected, EmailEvent::TraderRejected],
        'suspended' => [TraderStatus::Approved, TraderStatus::Suspended, EmailEvent::TraderSuspended],
        'reactivated' => [TraderStatus::Suspended, TraderStatus::Approved, EmailEvent::TraderReactivated],
    ]);

    it('confirms a trader application and a new one', function () {
        $profile = TraderProfile::factory()->for($this->customer)->create();

        TraderApplied::dispatch($profile, false);
        TraderApplied::dispatch($profile, true);

        Mail::assertQueued(TransactionalEmail::class, fn (TransactionalEmail $mail) => $mail->event === EmailEvent::TraderApplicationReceived, 2);
    });

    it('invites a staff member to the panel for 48 hours', function () {
        $staff = app(StaffService::class)->invite('سارة', 'sara@example.com', User::factory()->owner()->create());

        $mail = queuedEmail(EmailEvent::StaffInvite);
        expect($mail->to[0]['address'])->toBe($staff->email)
            ->and($mail->data['expires_in_hours'])->toBe(48)
            ->and($mail->data['links']['set_password'])->toStartWith(config('smartlife.admin_url').'/reset-password?token=');
    });

    it('sends the reset link of the store or of the panel', function () {
        $this->customer->sendPasswordResetNotification('store-token');
        $staff = User::factory()->staff()->create();
        $staff->sendPasswordResetNotification('panel-token');

        $mails = Mail::queued(TransactionalEmail::class, fn (TransactionalEmail $mail) => $mail->event === EmailEvent::PasswordReset)->values();
        expect($mails)->toHaveCount(2)
            ->and($mails[0]->data['links']['reset'])->toStartWith(config('smartlife.store_url').'/ar/auth/reset?token=store-token')
            ->and($mails[0]->data['expires_in_minutes'])->toBe(60)
            ->and($mails[1]->data['links']['reset'])->toStartWith(config('smartlife.admin_url').'/reset-password?token=panel-token');
    });

    it('sends a blocked customer order emails only', function () {
        $this->customer->update(['status' => 'blocked']);
        $profile = TraderProfile::factory()->for($this->customer)->create();

        OrderStatusChanged::dispatch($this->order, OrderStatus::PendingConfirmation, OrderStatus::Cancelled, ActorType::Admin, 'احتيال');
        TraderStatusChanged::dispatch($profile, TraderStatus::Approved, TraderStatus::Suspended, 'x');

        queuedEmail(EmailEvent::OrderCancelledByAdmin);
        Mail::assertQueuedCount(1);
    });

    it('sends nothing when the transaction rolls back', function () {
        try {
            DB::transaction(function () {
                app(MailService::class)->send(EmailEvent::OrderConfirmed, $this->customer, []);
                throw new RuntimeException('rollback');
            });
        } catch (RuntimeException) {
        }

        Mail::assertNothingQueued();
        expect(EmailLog::query()->count())->toBe(0);
    });

    it('queues after the commit with three tries, 1, 10 and 30 minutes apart', function () {
        OrderPlaced::dispatch($this->order);

        $mail = queuedEmail(EmailEvent::OrderPlaced);
        expect($mail->tries)->toBe(3)
            ->and($mail->backoff())->toBe([60, 600, 1800])
            ->and($mail->afterCommit)->toBeTrue();
    });
});

describe('sending', function () {
    it('renders through the frontend, signed, and logs queued then sent', function () {
        Http::fake(['store.test/*' => Http::response(['subject' => 'طلبك SL', 'html' => '<p>شكراً</p>'])]);

        $log = app(MailService::class)->send(EmailEvent::OrderConfirmed, $this->customer, ['order' => ['number' => 'SL-1']], $this->order);

        expect($log->status)->toBe(EmailStatus::Queued)
            ->and($log->fresh())->status->toBe(EmailStatus::Sent)
            ->and($log->fresh()->attempts)->toBe(1)
            ->and($log->fresh()->sent_at)->not->toBeNull()
            ->and($log->subject_type)->toBe('orders')
            ->and($log->subject_id)->toBe($this->order->id);

        Http::assertSent(function (Request $request) {
            $valid = hash_equals(EmailRenderer::sign($request->body(), 'render-secret'), $request->header('X-Signature')[0]);

            return $valid && $request->url() === 'https://store.test/api/emails/render'
                && $request['event'] === 'order.confirmed'
                && $request['locale'] === 'ar'
                && $request['data']['order']['number'] === 'SL-1';
        });
    });

    it('renders in the recipient language', function () {
        Http::fake(['store.test/*' => Http::response(['subject' => 'Your order', 'html' => '<p>Thanks</p>'])]);
        $this->customer->update(['locale' => 'en']);

        app(MailService::class)->send(EmailEvent::OrderConfirmed, $this->customer, []);

        Http::assertSent(fn (Request $request) => $request['locale'] === 'en');
        expect(EmailLog::query()->sole()->locale)->toBe('en');
    });

    it('logs a failure when the frontend cannot render, without failing the caller', function () {
        Http::fake(['store.test/*' => Http::response('down', 500)]);

        $log = app(MailService::class)->send(EmailEvent::OrderConfirmed, $this->customer, []);

        expect($log->fresh()->status)->toBe(EmailStatus::Failed)
            ->and($log->fresh()->error)->not->toBeEmpty();
    });
});
