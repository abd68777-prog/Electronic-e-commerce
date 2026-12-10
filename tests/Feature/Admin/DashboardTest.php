<?php

use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\TraderStatus;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use App\Models\Variant;

beforeEach(function () {
    $this->withHeader('Accept-Language', '');
    $this->travelTo('2026-03-15 10:00:00');
});

function dashboardAs(string $type): User
{
    app('auth')->forgetGuards();
    $admin = User::query()->where('type', $type)->first() ?? User::factory()->{$type}()->create();
    test()->withToken($admin->createToken('admin', ['admin'])->plainTextToken);

    return $admin;
}

function soldOrder(OrderStatus $status, string $total, string $submittedAt = '2026-03-10 09:00:00', OrderType $type = OrderType::Retail): Order
{
    return Order::factory()->create(['status' => $status, 'total' => $total, 'submitted_at' => $submittedAt, 'type' => $type]);
}

it('hides sales and pending traders from staff', function () {
    dashboardAs('staff');

    $this->getJson(route('admin.dashboard'))
        ->assertOk()
        ->assertJsonPath('data.sales', null)
        ->assertJsonPath('data.pending.traders_pending', null);
});

it('counts what waits for action', function () {
    dashboardAs('owner');
    soldOrder(OrderStatus::PendingReceiptReview, '10.00');
    soldOrder(OrderStatus::PendingConfirmation, '10.00');
    soldOrder(OrderStatus::PendingConfirmation, '10.00');
    soldOrder(OrderStatus::Confirmed, '10.00');
    soldOrder(OrderStatus::Preparing, '10.00');
    soldOrder(OrderStatus::OutForDelivery, '10.00');
    soldOrder(OrderStatus::ReceiptRejected, '10.00');
    $unpriced = Product::factory()->create();
    Variant::factory()->for($unpriced)->create(['retail_price' => null, 'wholesale_price' => null]);
    Variant::factory()->for(Product::factory())->create();
    User::factory()->trader(TraderStatus::Pending)->create();

    $this->getJson(route('admin.dashboard'))->assertJsonPath('data.pending', [
        'receipts_to_review' => 1,
        'cod_to_confirm' => 2,
        'confirmed_not_shipped' => 2,
        'receipts_rejected' => 1,
        'out_for_delivery' => 1,
        'products_pending_pricing' => 1,
        'traders_pending' => 1,
    ]);
});

it('sums confirmed orders and later at their total, split by type, for the month by default', function () {
    dashboardAs('owner');
    soldOrder(OrderStatus::Confirmed, '90.00');
    soldOrder(OrderStatus::Delivered, '210.50');
    soldOrder(OrderStatus::OutForDelivery, '1000.00', type: OrderType::Wholesale);
    soldOrder(OrderStatus::Cancelled, '5000.00');
    soldOrder(OrderStatus::PendingConfirmation, '700.00');
    soldOrder(OrderStatus::Delivered, '300.00', '2026-02-27 10:00:00');

    $this->getJson(route('admin.dashboard'))
        ->assertJsonPath('data.sales.from', '2026-03-01')
        ->assertJsonPath('data.sales.to', '2026-03-15')
        ->assertJsonPath('data.sales.orders_count', 3)
        ->assertJsonPath('data.sales.retail_total', '300.50')
        ->assertJsonPath('data.sales.wholesale_total', '1000.00');
});

it('counts the days in Damascus time', function () {
    dashboardAs('owner');
    soldOrder(OrderStatus::Confirmed, '50.00', '2026-03-01 22:30:00');

    $this->getJson(route('admin.dashboard', ['period' => 'custom', 'from' => '2026-03-02', 'to' => '2026-03-02']))
        ->assertJsonPath('data.sales.orders_count', 1);
    $this->getJson(route('admin.dashboard', ['period' => 'custom', 'from' => '2026-03-01', 'to' => '2026-03-01']))
        ->assertJsonPath('data.sales.orders_count', 0);
});

it('covers today and the last seven days', function () {
    dashboardAs('owner');
    soldOrder(OrderStatus::Confirmed, '10.00', '2026-03-15 08:00:00');
    soldOrder(OrderStatus::Confirmed, '20.00', '2026-03-09 08:00:00');
    soldOrder(OrderStatus::Confirmed, '40.00', '2026-03-08 08:00:00');

    $this->getJson(route('admin.dashboard', ['period' => 'today']))->assertJsonPath('data.sales.retail_total', '10.00');
    $this->getJson(route('admin.dashboard', ['period' => 'week']))
        ->assertJsonPath('data.sales.from', '2026-03-09')
        ->assertJsonPath('data.sales.retail_total', '30.00');
});

it('lists the ten best-selling products by quantity, with their names from the orders', function () {
    dashboardAs('owner');
    $products = Product::factory()->count(11)->create();
    $order = soldOrder(OrderStatus::Delivered, '10.00');
    foreach ($products as $index => $product) {
        OrderItem::factory()->create(['order_id' => $order->id, 'product_id' => $product->id, 'product_name_ar' => "منتج {$index}", 'qty' => $index + 1]);
    }
    OrderItem::factory()->create(['order_id' => soldOrder(OrderStatus::Cancelled, '10.00')->id, 'product_id' => $products[0]->id, 'qty' => 500]);

    $this->getJson(route('admin.dashboard'))
        ->assertJsonCount(10, 'data.sales.top_products')
        ->assertJsonPath('data.sales.top_products.0', ['product_id' => $products[10]->id, 'name' => 'منتج 10', 'qty' => 11]);
});

it('validates the period', function (array $query, string $field) {
    dashboardAs('owner');

    $this->getJson(route('admin.dashboard', $query))
        ->assertUnprocessable()
        ->assertJsonValidationErrors([$field], 'details');
})->with([
    'custom without from' => [['period' => 'custom', 'to' => '2026-03-02'], 'from'],
    'to before from' => [['period' => 'custom', 'from' => '2026-03-05', 'to' => '2026-03-01'], 'to'],
    'more than 366 days' => [['period' => 'custom', 'from' => '2025-01-01', 'to' => '2026-01-03'], 'to'],
    'an unknown period' => [['period' => 'year'], 'period'],
]);

it('names from and to in Arabic in the validation message', function () {
    dashboardAs('owner');

    $message = $this->withHeader('Accept-Language', 'ar')
        ->getJson(route('admin.dashboard', ['period' => 'custom', 'from' => '2026-03-05', 'to' => '2026-03-01']))
        ->assertUnprocessable()
        ->json('details.to.0');

    expect($message)->toContain('تاريخ النهاية')->toContain('تاريخ البداية')
        ->and($message)->not->toMatch('/\b(from|to)\b/');
});
