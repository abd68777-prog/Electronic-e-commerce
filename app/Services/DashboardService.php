<?php

namespace App\Services;

use App\Auth\Abilities;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\ProductRequestStatus;
use App\Enums\TraderStatus;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductRequest;
use App\Models\TraderProfile;
use App\Models\User;
use App\Services\Orders\AdminOrderService;
use App\Support\Money;
use Carbon\CarbonInterface;
use Carbon\CarbonPeriod;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The panel's home page: what waits for action, and sales for accounts with dashboard.sales.
 * Sales count confirmed orders and every later step, by submitted_at, at their total (after the
 * coupon, without the delivery fee), with days in Damascus time. Pound amounts add up each order's own goods in pounds (at the
 * rate saved with it, FX1); they are null when an order counted has no rate.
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
            'confirmed' => $count(OrderStatus::Confirmed),
            'preparing' => $count(OrderStatus::Preparing),
            // Waiting on the customer's new receipt, and on the delivery being marked done: neither
            // shows anywhere else on the home page, so such orders were easy to forget.
            'receipts_rejected' => $count(OrderStatus::ReceiptRejected),
            'out_for_delivery' => $count(OrderStatus::OutForDelivery),
            // As the products list filter pending_pricing: an active variant without a retail price.
            'products_pending_pricing' => Product::query()->whereHas('activeVariants', fn ($variant) => $variant->whereNull('retail_price'))->count(),
            'product_requests' => ProductRequest::query()->where('status', ProductRequestStatus::New)->count(),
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
        $orders = $this->counted($from, $to);
        $totals = $this->totals($orders);

        $days = Carbon::parse($from)->diffInDays(Carbon::parse($to)) + 1;
        $previousTo = Carbon::parse($from)->subDay();
        $previousFrom = $previousTo->copy()->subDays((int) $days - 1);
        $previous = $this->totals($this->counted($previousFrom->toDateString(), $previousTo->toDateString()));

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
            ...$totals,
            'previous' => [
                'from' => $previousFrom->toDateString(),
                'to' => $previousTo->toDateString(),
                ...collect($previous)->only(['orders_count', 'retail_total', 'wholesale_total', 'total', 'average_order_value'])->all(),
            ],
            'daily' => $this->daily($orders, $from, $to),
            'top_products' => $top->map(fn (object $row) => [
                'product_id' => $row->product_id === null ? null : (int) $row->product_id,
                'name' => (string) $row->name,
                'qty' => (int) $row->qty,
            ])->all(),
        ];
    }

    /**
     * The orders a period counts: confirmed and every later step, submitted in these Damascus days.
     *
     * @return Builder<Order>
     */
    private function counted(string $from, string $to): Builder
    {
        return Order::query()
            ->whereIn('status', CustomerService::CONFIRMED_STATUSES)
            ->where('submitted_at', '>=', Carbon::parse($from, AdminOrderService::TIMEZONE)->startOfDay()->utc())
            ->where('submitted_at', '<=', Carbon::parse($to, AdminOrderService::TIMEZONE)->endOfDay()->utc());
    }

    /**
     * Counts and sums of some orders, in SQL on decimals (never floats).
     *
     * @param  Builder<Order>  $orders
     * @return array{orders_count: int, retail_total: string, wholesale_total: string, total: string, retail_total_syp: string|null, wholesale_total_syp: string|null, total_syp: string|null, average_order_value: string}
     */
    private function totals(Builder $orders): array
    {
        $syp = $this->sypExpression();
        $row = (clone $orders)->toBase()
            ->selectRaw('COUNT(*) as orders_count')
            ->selectRaw('COALESCE(SUM(exchange_rate IS NULL), 0) as without_rate')
            ->selectRaw('COALESCE(SUM(CASE WHEN type = ? THEN '.Order::GOODS_SQL.' END), 0) as retail_total', [OrderType::Retail->value])
            ->selectRaw('COALESCE(SUM(CASE WHEN type = ? THEN '.Order::GOODS_SQL.' END), 0) as wholesale_total', [OrderType::Wholesale->value])
            ->selectRaw("COALESCE(SUM(CASE WHEN type = ? THEN {$syp} END), 0) as retail_total_syp", [OrderType::Retail->value])
            ->selectRaw("COALESCE(SUM(CASE WHEN type = ? THEN {$syp} END), 0) as wholesale_total_syp", [OrderType::Wholesale->value])
            ->first();

        $count = (int) $row->orders_count;
        $retail = Money::format((string) $row->retail_total);
        $wholesale = Money::format((string) $row->wholesale_total);
        $total = Money::format(bcadd($retail, $wholesale, 2));
        $hasRates = (int) $row->without_rate === 0;
        $retailSyp = bcadd((string) $row->retail_total_syp, '0', 0);
        $wholesaleSyp = bcadd((string) $row->wholesale_total_syp, '0', 0);

        return [
            'orders_count' => $count,
            'retail_total' => $retail,
            'wholesale_total' => $wholesale,
            'total' => $total,
            'retail_total_syp' => $hasRates ? $retailSyp : null,
            'wholesale_total_syp' => $hasRates ? $wholesaleSyp : null,
            'total_syp' => $hasRates ? bcadd($retailSyp, $wholesaleSyp, 0) : null,
            'average_order_value' => $count === 0 ? '0.00' : Money::format(bcdiv($total, (string) $count, 10)),
        ];
    }

    /**
     * Every Damascus day of the period, with no sales as zero.
     *
     * @param  Builder<Order>  $orders
     * @return list<array{date: string, orders_count: int, total: string, total_syp: string|null}>
     */
    private function daily(Builder $orders, string $from, string $to): array
    {
        // Damascus has kept UTC+3 all year since 2022, so one offset covers the period.
        $offset = Carbon::parse($from, AdminOrderService::TIMEZONE)->format('P');
        $syp = $this->sypExpression();
        $rows = (clone $orders)->toBase()
            ->selectRaw("DATE(CONVERT_TZ(submitted_at, '+00:00', ?)) as day", [$offset])
            ->selectRaw('COUNT(*) as orders_count')
            ->selectRaw('SUM('.Order::GOODS_SQL.') as total')
            ->selectRaw("SUM({$syp}) as total_syp")
            ->selectRaw('SUM(exchange_rate IS NULL) as without_rate')
            ->groupBy('day')
            ->get()
            ->keyBy('day');

        return collect(CarbonPeriod::create($from, $to))->map(function (CarbonInterface $date) use ($rows): array {
            $row = $rows->get($date->toDateString());

            return [
                'date' => $date->toDateString(),
                'orders_count' => (int) ($row->orders_count ?? 0),
                'total' => Money::format((string) ($row->total ?? '0')),
                'total_syp' => $row === null ? '0' : ((int) $row->without_rate === 0 ? bcadd((string) $row->total_syp, '0', 0) : null),
            ];
        })->values()->all();
    }

    /**
     * One order's goods (total less delivery fee) in pounds, as Money::toSyp: up to the pound step, at the order's own rate.
     * NULL for an order without a rate. Exact: total and exchange_rate are decimals.
     */
    private function sypExpression(): string
    {
        $step = (int) config('smartlife.exchange_rate.syp_step');

        return 'CEILING('.Order::GOODS_SQL." * exchange_rate / {$step}) * {$step}";
    }
}
