<?php

use App\Enums\EmailEvent;
use App\Enums\EmailStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\ReceiptStatus;
use App\Mail\TransactionalEmail;
use App\Models\AdminNotification;
use App\Models\AuditLog;
use App\Models\EmailLog;
use App\Models\Order;
use App\Models\PaymentReceipt;
use App\Models\User;
use App\Services\Auth\AdminAuthService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;

/*
| AUDIT1: the fixes from the review before going live — account recovery, email changes,
| failed-email alerts, refunds due, and protection against irreversible order mistakes.
*/

beforeEach(function () {
    Mail::fake();
    $this->withHeader('Accept-Language', '');
});

function readinessToken(User $user, string $ability = 'admin'): string
{
    return $user->createToken($ability, [$ability])->plainTextToken;
}

function readinessAs(?string $token): void
{
    app('auth')->forgetGuards();
    test()->flushHeaders()->withHeader('Accept-Language', '');

    if ($token !== null) {
        test()->withToken($token);
    }
}

describe('panel password', function () {
    it('changes the password with the current one and signs out the other sessions', function () {
        $staff = User::factory()->staff()->create(['password' => 'old-password']);
        $other = readinessToken($staff);
        readinessAs(readinessToken($staff));

        $this->putJson('/api/v1/admin/me/password', ['current_password' => 'wrong', 'password' => 'new-password-1'])
            ->assertUnprocessable()->assertJsonPath('details.current_password.0', 'كلمة المرور الحالية مش صحيحة.');
        $this->putJson('/api/v1/admin/me/password', ['current_password' => 'old-password', 'password' => 'new-password-1'])
            ->assertOk()->assertExactJson(['data' => ['revoked_sessions' => 1]]);

        expect(Hash::check('new-password-1', $staff->fresh()->password))->toBeTrue()
            ->and($staff->tokens()->count())->toBe(1)
            ->and(AuditLog::query()->where('action', 'account.password_changed')->sole()->subject_id)->toBe($staff->id);

        $this->getJson('/api/v1/admin/me')->assertOk();
        readinessAs($other);
        $this->getJson('/api/v1/admin/me')->assertUnauthorized();
    });

    it('refuses a new password without a digit or the same as the current one', function (string $password, string $message) {
        readinessAs(readinessToken(User::factory()->staff()->create(['password' => 'old-password-1'])));

        $this->putJson('/api/v1/admin/me/password', ['current_password' => 'old-password-1', 'password' => $password])
            ->assertUnprocessable()->assertJsonPath('details.password.0', $message);
    })->with([
        'no digit' => ['long-enough', 'كلمة المرور لازم يكون فيها رقم واحد على الأقل.'],
        'the same' => ['old-password-1', 'كلمة المرور الجديدة لازم تكون مختلفة عن الحالية.'],
    ]);

    it('gives panel tokens a 7-day lifetime', function () {
        $owner = User::factory()->owner()->create(['password' => 'secret-pass']);

        $this->postJson('/api/v1/admin/auth/login', ['email' => $owner->email, 'password' => 'secret-pass'])->assertOk();

        expect($owner->tokens()->sole()->expires_at->between(now()->addDays(7)->subMinute(), now()->addDays(7)->addMinute()))->toBeTrue();
    });

    it('recovers the owner from the server with owner:reset-password', function () {
        $owner = User::factory()->owner()->create(['password' => 'forgotten']);
        readinessToken($owner);

        $this->artisan('owner:reset-password')->assertSuccessful();

        $log = AuditLog::query()->where('action', 'account.password_reset_by_server')->sole();
        expect(Hash::check('forgotten', $owner->fresh()->password))->toBeFalse()
            ->and($owner->tokens()->count())->toBe(0)
            ->and($log->subject_id)->toBe($owner->id)
            ->and($log->actor_id)->toBeNull();
    });

    it('prints a password the owner can sign in with', function () {
        $owner = User::factory()->owner()->create();
        $password = app(AdminAuthService::class)->resetOwnerPassword()['password'];

        $this->postJson('/api/v1/admin/auth/login', ['email' => $owner->email, 'password' => $password])->assertOk();
    });

    it('fails without an owner account', function () {
        $this->artisan('owner:reset-password')->assertFailed();
    });
});

describe('store account email', function () {
    it('lets the customer change their email with their password, and drops reset links to the old one', function () {
        $user = User::factory()->customer()->create(['email' => 'old@example.com', 'password' => 'secret-pass']);
        User::factory()->customer()->create(['email' => 'taken@example.com']);
        DB::table('password_reset_tokens')->insert(['email' => 'old@example.com', 'token' => 'x', 'created_at' => now()]);
        readinessAs(readinessToken($user, 'store'));

        $this->putJson('/api/v1/me/email', ['current_password' => 'wrong', 'email' => 'new@example.com'])
            ->assertUnprocessable()->assertJsonValidationErrors('current_password', 'details');
        $this->putJson('/api/v1/me/email', ['current_password' => 'secret-pass', 'email' => 'taken@example.com'])
            ->assertUnprocessable()->assertJsonValidationErrors('email', 'details');
        $this->putJson('/api/v1/me/email', ['current_password' => 'secret-pass', 'email' => ' New@Example.com '])
            ->assertOk()->assertJsonPath('data.email', 'new@example.com');

        expect(DB::table('password_reset_tokens')->where('email', 'old@example.com')->exists())->toBeFalse();
    });

    it('lets the owner correct a customer email, audited', function () {
        $customer = User::factory()->customer()->create(['email' => 'typo@gmial.com']);
        readinessAs(readinessToken(User::factory()->owner()->create()));

        $this->putJson("/api/v1/admin/customers/{$customer->id}/email", ['email' => 'right@gmail.com'])
            ->assertOk()->assertJsonPath('data.email', 'right@gmail.com');

        $log = AuditLog::query()->where('action', 'customer.email_changed')->sole();
        expect($log->before)->toBe(['email' => 'typo@gmial.com'])->and($log->after)->toBe(['email' => 'right@gmail.com']);

        $this->putJson('/api/v1/admin/customers/'.User::factory()->staff()->create()->id.'/email', ['email' => 'x@example.com'])->assertNotFound();
    });
});

describe('failed emails', function () {
    it('marks the log failed and tells the owner once an hour, not staff', function () {
        $first = EmailLog::factory()->create(['to_email' => 'a@example.com', 'type' => EmailEvent::OrderPlaced->value]);
        $second = EmailLog::factory()->create();

        (new TransactionalEmail(EmailEvent::OrderPlaced, 'ar', [], $first->id))->failed(new RuntimeException('render endpoint down'));
        (new TransactionalEmail(EmailEvent::OrderPlaced, 'ar', [], $second->id))->failed(new RuntimeException('render endpoint down'));

        expect($first->fresh()->status)->toBe(EmailStatus::Failed)
            ->and($second->fresh()->error)->toBe('render endpoint down')
            ->and(AdminNotification::query()->sole()->data)->toEqual(['type' => 'order.placed', 'to_email' => 'a@example.com', 'error' => 'render endpoint down']);

        readinessAs(readinessToken(User::factory()->owner()->create()));
        $this->getJson('/api/v1/admin/notifications')->assertJsonPath('data.0.type', 'email.failed');
        readinessAs(readinessToken(User::factory()->staff()->create()));
        $this->getJson('/api/v1/admin/notifications')->assertJsonCount(0, 'data')->assertJsonPath('meta.unread_count', 0);

        $this->travel(61)->minutes();
        (new TransactionalEmail(EmailEvent::OrderPlaced, 'ar', [], $second->id))->failed(new RuntimeException('still down'));
        expect(AdminNotification::query()->count())->toBe(2);
    });
});

describe('orders', function () {
    it('flags a refund to check for a ShamCash order cancelled with its receipt under review, without promising it to the customer', function (ReceiptStatus $receipt, bool $due) {
        $customer = User::factory()->customer()->create();
        $order = Order::factory()->for($customer)->create(['status' => OrderStatus::PendingReceiptReview, 'payment_method' => PaymentMethod::Shamcash]);
        PaymentReceipt::factory()->for($order)->create(['status' => $receipt]);

        readinessAs(readinessToken($customer, 'store'));
        $this->postJson("/api/v1/orders/{$order->number}/cancel", ['reason' => 'غيرت رأيي'])->assertOk()->assertJsonPath('data.refund_notice', false);

        readinessAs(readinessToken(User::factory()->owner()->create()));
        $this->getJson("/api/v1/admin/orders/{$order->id}")->assertOk()->assertJsonPath('data.refund_due', $due);
        expect(AdminNotification::query()->where('type', 'order.cancelled_by_customer')->sole()->data['refund_due'])->toBe($due);
    })->with([
        'receipt under review' => [ReceiptStatus::Pending, true],
        'receipt rejected' => [ReceiptStatus::Rejected, false],
    ]);

    it('asks for confirm before skipping a delivery step', function () {
        $order = Order::factory()->create(['status' => OrderStatus::Confirmed]);
        readinessAs(readinessToken(User::factory()->staff()->create()));

        $this->postJson("/api/v1/admin/orders/{$order->id}/advance", ['to' => 'DELIVERED'])
            ->assertConflict()
            ->assertJsonPath('code', 'CONFIRMATION_REQUIRED')
            ->assertJsonPath('details.skipped', ['PREPARING', 'OUT_FOR_DELIVERY']);
        $this->postJson("/api/v1/admin/orders/{$order->id}/advance", ['to' => 'PREPARING'])->assertOk();
        $this->postJson("/api/v1/admin/orders/{$order->id}/advance", ['to' => 'DELIVERED', 'confirm' => true])
            ->assertOk()->assertJsonPath('data.status', 'DELIVERED');
    });

    it('lets the owner take a mistaken step back, without emailing the customer', function () {
        $order = Order::factory()->create(['status' => OrderStatus::Confirmed]);
        $owner = User::factory()->owner()->create();
        readinessAs(readinessToken($owner));

        $this->getJson("/api/v1/admin/orders/{$order->id}")->assertJsonPath('data.revert_to', null);
        $this->postJson("/api/v1/admin/orders/{$order->id}/revert", ['reason' => 'x'])->assertConflict()->assertJsonPath('code', 'STATE_CONFLICT');

        $this->postJson("/api/v1/admin/orders/{$order->id}/advance", ['to' => 'OUT_FOR_DELIVERY', 'confirm' => true])->assertOk();
        $detail = fn (): TestResponse => $this->getJson("/api/v1/admin/orders/{$order->id}");
        $detail()->assertJsonPath('data.revert_to', 'CONFIRMED');
        expect($detail()->json('data.available_actions'))->toContain('revert');
        Mail::assertQueuedCount(1);

        $this->postJson("/api/v1/admin/orders/{$order->id}/revert", ['reason' => ''])->assertUnprocessable();
        $this->postJson("/api/v1/admin/orders/{$order->id}/revert", ['reason' => 'ضغطة بالغلط'])
            ->assertOk()
            ->assertJsonPath('data.status', 'CONFIRMED')
            ->assertJsonPath('data.admin_timeline.1.reason', 'ضغطة بالغلط');

        Mail::assertQueuedCount(1);
        expect(AuditLog::query()->where('action', 'order.revert')->sole()->after['status'])->toBe('CONFIRMED');
    });

    it('does not offer the revert to staff', function () {
        $order = Order::factory()->create(['status' => OrderStatus::Confirmed]);
        readinessAs(readinessToken(User::factory()->staff()->create()));
        $this->postJson("/api/v1/admin/orders/{$order->id}/advance", ['to' => 'PREPARING'])->assertOk();

        $response = $this->getJson("/api/v1/admin/orders/{$order->id}")->assertJsonPath('data.revert_to', null);
        expect($response->json('data.available_actions'))->not->toContain('revert');
        $this->postJson("/api/v1/admin/orders/{$order->id}/revert", ['reason' => 'x'])->assertForbidden();
    });
});
