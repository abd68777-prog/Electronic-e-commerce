<?php

namespace App\Services;

use App\Auth\Abilities;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\TraderStatus;
use App\Models\Order;
use App\Models\Product;
use App\Models\TraderProfile;
use App\Models\User;
use App\Services\Orders\AdminOrderService;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The panel's home page: what waits for action, and sales for accounts with dashboard.sales.
 * Sales count confirmed orders and every later step, by submitted_at, at their total (after the
 * coupon), with days in Damascus time.
 */
class DashboardService
{
    public const PERIODS = ['today', 'week', 'month', 'custom'];

    public const MAX_DAYS = 366;

    private const TOP_PRODUCTS = 10;

    /**
     * @return array{pending: array<string, int|null>, sales: array<string, mixed>|null}
     */
    public function summary(User $user, string $period, ?string $from, ?string $to): array
    {
        return [
            'pending' => $this->pending($user),
            'sales' => $user->can(Abilities::DASHBOARD_SALES) ? $this->sales(...$this->range($period, $from, $to)) : null,
        ];
    }

    /**
     * The Damascus dates a period covers.
     *
     * @return array{0: string, 1: string}
     */
    public function range(string $period, ?string $from, ?string $to): array
    {
        $today = Carbon::now(AdminOrderService::TIMEZONE)->startOfDay();

        return match ($period) {
            'today' => [$today->toDateString(), $today->toDateString()],
            'week' => [$today->copy()->subDays(6)->toDateString(), $today->toDateString()],
            'month' => [$today->copy()->startOfMonth()->toDateString(), $today->toDateString()],
            default => [(string) $from, (string) $to],
        };
    }

    /**
     * @return array<string, int|null>
     */
    private function pending(User $user): array
    {
        $byStatus = Order::query()
            ->whereIn('status', [OrderStatus::PendingReceiptReview, OrderStatus::ReceiptRejected, OrderStatus::PendingConfirmation, OrderStatus::Confirmed, OrderStatus::Preparing, OrderStatus::OutForDelivery])
            ->selectRaw('status, COUNT(*) as orders')
            ->groupBy('status')
            ->toBase()
            ->pluck('orders', 'status');
        $count = fn (OrderStatus ...$statuses) => (int) collect($statuses)->sum(fn (OrderStatus $status) => $byStatus[$status->value] ?? 0);

        return [
            'receipts_to_review' => $count(OrderStatus::PendingReceiptReview),
            'cod_to_confirm' => $count(OrderStatus::PendingConfirmation),
            'confirmed_not_shipped' => $count(OrderStatus::Confirmed, OrderStatus::Preparing),
            // Waiting on the customer's new receipt, and on the delivery being marked done: neither
            // shows anywhere else on the home page, so such orders were easy to forget.
            'receipts_rejected' => $count(OrderStatus::ReceiptRejected),
            'out_for_delivery' => $count(OrderStatus::OutForDelivery),
            // As the products list filter pending_pricing: an active variant without a retail price.
            'products_pending_pricing' => Product::query()->whereHas('activeVariants', fn ($variant) => $variant->whereNull('retail_price'))->count(),
            'traders_pending' => $user->can(Abilities::TRADERS_MANAGE)
                ? TraderProfile::query()->where('status', TraderStatus::Pending)->count()
                : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function sales(string $from, string $to): array
    {
        $orders = Order::query()
            ->whereIn('status', CustomerService::CONFIRMED_STATUSES)
            ->where('submitted_at', '>=', Carbon::parse($from, AdminOrderService::TIMEZONE)->startOfDay()->utc())
            ->where('submitted_at', '<=', Carbon::parse($to, AdminOrderService::TIMEZONE)->endOfDay()->utc());

        $totals = (clone $orders)->toBase()
            ->selectRaw('COUNT(*) as orders_count')
            ->selectRaw('COALESCE(SUM(CASE WHEN type = ? THEN total END), 0) as retail_total', [OrderType::Retail->value])
            ->selectRaw('COALESCE(SUM(CASE WHEN type = ? THEN total END), 0) as wholesale_total', [OrderType::Wholesale->value])
            ->first();

        $name = app()->getLocale() === 'en' ? 'COALESCE(NULLIF(MAX(order_items.product_name_en), \'\'), MAX(order_items.product_name_ar))' : 'MAX(order_items.product_name_ar)';
        $top = DB::table('order_items')
            ->joinSub((clone $orders)->toBase()->select('id'), 'counted', 'counted.id', '=', 'order_items.order_id')
            ->selectRaw("order_items.product_id, {$name} as name, SUM(order_items.qty) as qty")
            ->groupBy('order_items.product_id')
            ->orderByDesc('qty')
            ->orderBy('order_items.product_id')
            ->limit(self::TOP_PRODUCTS)
            ->get();

        return [
            'from' => $from,
            'to' => $to,
            'orders_count' => (int) $totals->orders_count,
            'retail_total' => Money::format((string) $totals->retail_total),
            'wholesale_total' => Money::format((string) $totals->wholesale_total),
            'top_products' => $top->map(fn (object $row) => [
                'product_id' => $row->product_id === null ? null : (int) $row->product_id,
                'name' => (string) $row->name,
                'qty' => (int) $row->qty,
            ])->all(),
        ];
    }
}
