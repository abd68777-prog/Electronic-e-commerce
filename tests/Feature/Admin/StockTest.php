<?php

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\ReceiptStatus;
use App\Models\AuditLog;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PaymentReceipt;
use App\Models\Product;
use App\Models\User;
use App\Models\Variant;

beforeEach(function () {
    $this->withHeader('Accept-Language', '');
});

function stockAs(string $type): User
{
    app('auth')->forgetGuards();
    $admin = User::query()->where('type', $type)->first() ?? User::factory()->{$type}()->create();
    test()->withToken($admin->createToken('admin', ['admin'])->plainTextToken);

    return $admin;
}

function stockedVariant(?int $stock): Variant
{
    $product = Product::factory()->published()->create();
    $product->variants()->update(['stock_qty' => $stock]);

    return $product->variants()->sole();
}

/**
 * @param  array<int, int>  $lines  variant id => qty
 */
function orderFor(array $lines, OrderStatus $status = OrderStatus::PendingConfirmation, array $attributes = []): Order
{
    $order = Order::factory()->create(['status' => $status, ...$attributes]);

    foreach ($lines as $variantId => $qty) {
        OrderItem::factory()->create([
            'order_id' => $order->id,
            'variant_id' => $variantId,
            'product_id' => Variant::query()->find($variantId)->product_id,
            'qty' => $qty,
        ]);
    }

    return $order;
}

describe('setting the stock', function () {
    it('lets the owner set it, which sets the availability and is audited', function () {
        stockAs('owner');
        $variant = stockedVariant(null);
        $put = fn (int $qty) => $this->putJson(route('admin.products.variants', $variant->product_id), ['variants' => [['id' => $variant->id, 'stock_qty' => $qty]]]);

        $put(0)->assertOk();
        expect($variant->fresh())->stock_qty->toBe(0)->is_available->toBeFalse()
            ->and($variant->product->fresh()->is_available)->toBeFalse();

        $put(5)->assertOk();
        expect($variant->fresh())->stock_qty->toBe(5)->is_available->toBeTrue();

        expect(AuditLog::query()->where('action', 'variant.updated')->get()->pluck('after.stock_qty')->all())->toBe([0, 5]);
    });

    it('shows the stock to staff but does not let them change it', function () {
        stockAs('staff');
        $variant = stockedVariant(4);

        $this->getJson(route('admin.products.show', $variant->product_id))->assertJsonPath('data.variants.0.stock_qty', 4);
        $this->putJson(route('admin.products.variants', $variant->product_id), ['variants' => [['id' => $variant->id, 'stock_qty' => 9]]])
            ->assertForbidden();
        expect($variant->fresh()->stock_qty)->toBe(4);
    });

    it('never sends the stock to the store', function () {
        $variant = stockedVariant(4);

        $response = $this->getJson(route('store.products.show', $variant->product->slug))->assertOk();

        expect($response->getContent())->not->toContain('stock_qty');
    });
});

describe('confirming and cancelling', function () {
    it('takes the items off tracked variants when the order is confirmed', function () {
        stockAs('staff');
        $tracked = stockedVariant(5);
        $untracked = stockedVariant(null);
        $order = orderFor([$tracked->id => 2, $untracked->id => 3]);

        $this->postJson(route('admin.orders.confirm', $order))->assertOk()->assertJsonPath('data.status', 'CONFIRMED');

        expect($tracked->fresh()->stock_qty)->toBe(3)
            ->and($untracked->fresh()->stock_qty)->toBeNull()
            ->and($order->items()->pluck('stock_taken', 'variant_id')->all())->toEqual([$tracked->id => 2, $untracked->id => 0]);
    });

    it('takes the stock when a ShamCash receipt is accepted', function () {
        stockAs('staff');
        $variant = stockedVariant(2);
        $order = orderFor([$variant->id => 2], OrderStatus::PendingReceiptReview, ['payment_method' => PaymentMethod::Shamcash]);
        PaymentReceipt::factory()->create(['order_id' => $order->id, 'status' => ReceiptStatus::Pending]);

        $this->postJson(route('admin.orders.confirm', $order))->assertOk();

        expect($variant->fresh())->stock_qty->toBe(0)->is_available->toBeFalse()
            ->and($variant->product->fresh()->is_available)->toBeFalse();
    });

    it('refuses to confirm an order asking for more than is left, and changes nothing', function () {
        stockAs('staff');
        $short = stockedVariant(1);
        $enough = stockedVariant(10);
        $order = orderFor([$short->id => 3, $enough->id => 2]);

        $this->postJson(route('admin.orders.confirm', $order))
            ->assertConflict()
            ->assertJsonPath('code', 'OUT_OF_STOCK')
            ->assertJsonPath('message', 'الكمية المتوفرة لا تكفي لهذا الطلب.')
            ->assertJsonPath('details.items', [[
                'order_item_id' => $order->items()->where('variant_id', $short->id)->value('id'),
                'variant_id' => $short->id,
                'product_name' => $order->items()->where('variant_id', $short->id)->value('product_name_ar'),
                'qty' => 3,
                'stock_qty' => 1,
            ]]);

        expect($order->fresh()->status)->toBe(OrderStatus::PendingConfirmation)
            ->and($short->fresh()->stock_qty)->toBe(1)
            ->and($enough->fresh()->stock_qty)->toBe(10)
            ->and($order->statusHistory()->count())->toBe(0);
    });

    it('gives the stock back when a confirmed order is cancelled', function () {
        stockAs('owner');
        $variant = stockedVariant(2);
        $order = orderFor([$variant->id => 2]);
        $this->postJson(route('admin.orders.confirm', $order))->assertOk();
        expect($variant->fresh()->is_available)->toBeFalse();

        $this->postJson(route('admin.orders.cancel', $order), ['reason' => 'ألغى الزبون بالهاتف'])->assertOk();

        expect($variant->fresh())->stock_qty->toBe(2)->is_available->toBeTrue()
            ->and($order->items()->sum('stock_taken'))->toBe(0);
    });

    it('gives back only what was taken', function () {
        stockAs('owner');
        $variant = stockedVariant(null);
        $order = orderFor([$variant->id => 2]);
        $this->postJson(route('admin.orders.confirm', $order))->assertOk();
        // Tracked only after the order was confirmed: nothing was taken, so nothing comes back.
        $variant->update(['stock_qty' => 7]);

        $this->postJson(route('admin.orders.cancel', $order), ['reason' => 'خطأ'])->assertOk();

        expect($variant->fresh()->stock_qty)->toBe(7);
    });

    it('leaves the stock alone when an order is cancelled before confirmation', function () {
        stockAs('staff');
        $variant = stockedVariant(4);

        $this->postJson(route('admin.orders.cancel', orderFor([$variant->id => 2])), ['reason' => 'خطأ'])->assertOk();

        expect($variant->fresh()->stock_qty)->toBe(4);
    });
});

describe('the store', function () {
    it('refuses to put more in the cart than is left, counting what is already there', function () {
        $variant = stockedVariant(3);
        $customer = User::factory()->customer()->create();
        $this->withToken($customer->createToken('store', ['store'])->plainTextToken);

        $this->postJson(route('store.cart.items.store'), ['variant_id' => $variant->id, 'qty' => 2])->assertOk();
        $this->postJson(route('store.cart.items.store'), ['variant_id' => $variant->id, 'qty' => 2])
            ->assertStatus(409)
            ->assertJsonPath('code', 'ITEM_UNAVAILABLE')
            ->assertJsonPath('details.lines.0', ['variant_id' => $variant->id, 'status' => 'not_enough_stock']);

        $itemId = $customer->cart->items()->value('id');
        $this->patchJson(route('store.cart.items.update', $itemId), ['qty' => 4])
            ->assertStatus(409)
            ->assertJsonPath('details.lines.0.status', 'not_enough_stock');
        $this->patchJson(route('store.cart.items.update', $itemId), ['qty' => 3])->assertOk();
    });

    it('flags a cart line that asks for more than is left, and keeps it when unavailable lines are cleared', function () {
        $variant = stockedVariant(5);
        $customer = User::factory()->customer()->create();
        $this->withToken($customer->createToken('store', ['store'])->plainTextToken);
        $this->postJson(route('store.cart.items.store'), ['variant_id' => $variant->id, 'qty' => 4])->assertOk();
        $variant->update(['stock_qty' => 2]);

        $this->getJson(route('store.cart.show'))
            ->assertJsonPath('data.lines.0.status', 'not_enough_stock')
            ->assertJsonPath('data.has_blocking_lines', true);
        $this->deleteJson(route('store.cart.unavailable'))->assertJsonCount(1, 'data.lines');
    });
});
