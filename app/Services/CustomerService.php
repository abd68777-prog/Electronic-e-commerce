<?php

namespace App\Services;

use App\Enums\AuditType;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\TraderStatus;
use App\Enums\UserStatus;
use App\Enums\UserType;
use App\Models\Order;
use App\Models\TraderProfile;
use App\Models\User;
use App\Services\Orders\AdminOrderService;
use App\Support\Money;
use App\Support\Phone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The panel's lists and pages of store accounts (customers and traders).
 */
class CustomerService
{
    /** Orders that count towards confirmed_total: confirmed and every later step. */
    public const CONFIRMED_STATUSES = [OrderStatus::Confirmed, OrderStatus::Preparing, OrderStatus::OutForDelivery, OrderStatus::Delivered];

    /** The customers list's sorts: a leading "-" is descending. */
    public const SORTS = ['orders', '-orders', 'total', '-total', 'created', '-created'];

    private const SORT_COLUMNS = ['orders' => 'orders_count', 'total' => 'confirmed_total', 'created' => 'created_at'];

    /** The traders list's sorts: a leading "-" is descending; total is wholesale_total. */
    public const TRADER_SORTS = ['orders', '-orders', 'total', '-total'];

    public function __construct(
        private readonly AccountService $account,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * The panel corrects a store account's email (a typo at sign-up, a lost mailbox), audited.
     */
    public function changeEmail(User $user, string $email): User
    {
        return DB::transaction(function () use ($user, $email): User {
            $before = $user->email;
            $this->account->replaceEmail($user, $email);

            if ($before !== $email) {
                $this->audit->log(AuditType::Customer, 'customer.email_changed', 'user', ['email' => $before], ['email' => $email], $user->id);
            }

            return $user;
        });
    }

    /**
     * Store accounts with orders_count and confirmed_total, newest first unless sorted. from/to are
     * Damascus dates on the sign-up date. Equal values keep the newest account first.
     *
     * @param  array{type?: string, status?: string, q?: string, sort?: string, from?: string, to?: string}  $filters
     * @return Builder<User>
     */
    public function customersQuery(array $filters): Builder
    {
        $sort = $filters['sort'] ?? '-created';
        $column = self::SORT_COLUMNS[ltrim($sort, '-')];

        return $this->withOrderTotals(User::query())
            ->whereIn('type', [UserType::Customer, UserType::Trader])
            ->with('traderProfile')
            ->when(isset($filters['type']), fn ($query) => $query->where('type', $filters['type']))
            ->when(isset($filters['status']), fn ($query) => $query->where('status', $filters['status']))
            ->when(isset($filters['from']), fn ($query) => $query->where('created_at', '>=', Carbon::parse($filters['from'], AdminOrderService::TIMEZONE)->startOfDay()->utc()))
            ->when(isset($filters['to']), fn ($query) => $query->where('created_at', '<=', Carbon::parse($filters['to'], AdminOrderService::TIMEZONE)->endOfDay()->utc()))
            ->when(filled($filters['q'] ?? null), fn ($query) => $query->where(fn ($match) => $this->matchPerson($match, $filters['q'])))
            // A customer without orders has a NULL confirmed_total, which MySQL sorts as the lowest.
            ->orderBy($column, str_starts_with($sort, '-') ? 'desc' : 'asc')
            ->orderByDesc('id');
    }

    /**
     * Trader profiles in one status with orders_count, wholesale_total and the decider, in this
     * query (no query per row). Sorted by sort when given, then by the default order: pending ones
     * oldest application first, the others latest decision first.
     *
     * @return Builder<TraderProfile>
     */
    public function tradersQuery(TraderStatus $status, ?string $q, ?string $sort = null): Builder
    {
        $query = $this->tradersMatching($q)
            ->with(['user', 'governorate', 'decidedBy:id,name'])
            ->where('status', $status)
            ->select('trader_profiles.*')
            ->addSelect([
                'orders_count' => Order::query()->selectRaw('COUNT(*)')->whereColumn('orders.user_id', 'trader_profiles.user_id'),
                'wholesale_total' => $this->wholesaleTotal(),
            ]);

        if ($sort !== null) {
            // A trader without wholesale orders has a NULL total, which MySQL sorts as the lowest.
            $query->orderBy(ltrim($sort, '-') === 'orders' ? 'orders_count' : 'wholesale_total', str_starts_with($sort, '-') ? 'desc' : 'asc');
        }

        return $status === TraderStatus::Pending
            ? $query->orderBy('submitted_at')->orderBy('id')
            : $query->orderByDesc('decided_at')->orderByDesc('id');
    }

    /**
     * How many traders of each status match the same search: the counts on the list's tabs.
     *
     * @return array<string, int>
     */
    public function traderStatusCounts(?string $q): array
    {
        $counts = $this->tradersMatching($q)->toBase()
            ->selectRaw('status, COUNT(*) as traders')
            ->groupBy('status')
            ->pluck('traders', 'status');

        return collect(TraderStatus::cases())
            ->mapWithKeys(fn (TraderStatus $status) => [$status->value => (int) ($counts[$status->value] ?? 0)])
            ->all();
    }

    /**
     * A trader's confirmed wholesale purchases: wholesale orders confirmed and at every later step,
     * without their delivery fees.
     */
    public function traderWholesaleTotal(TraderProfile $profile): string
    {
        return Money::format((string) (Order::query()
            ->where('user_id', $profile->user_id)
            ->where('type', OrderType::Wholesale)
            ->whereIn('status', self::CONFIRMED_STATUSES)
            ->selectRaw('COALESCE(SUM('.Order::GOODS_SQL.'), 0) as goods')
            ->value('goods')));
    }

    /**
     * @return Builder<TraderProfile>
     */
    private function tradersMatching(?string $q): Builder
    {
        return TraderProfile::query()
            ->when(filled($q), fn ($query) => $query->where(function ($match) use ($q): void {
                $match->where('shop_name', 'like', '%'.trim($q).'%')
                    ->orWhereHas('user', fn ($user) => $this->matchPerson($user, $q));
            }));
    }

    /**
     * @return Builder<Order>
     */
    private function wholesaleTotal(): Builder
    {
        return Order::query()
            ->selectRaw('SUM('.Order::GOODS_SQL.')')
            ->whereColumn('orders.user_id', 'trader_profiles.user_id')
            ->where('type', OrderType::Wholesale)
            ->whereIn('status', self::CONFIRMED_STATUSES);
    }

    /**
     * A store account with its counts; admin accounts are not found.
     */
    public function findStoreUser(int $id): User
    {
        return $this->withOrderTotals(User::query())
            ->whereIn('type', [UserType::Customer, UserType::Trader])
            ->findOrFail($id);
    }

    /**
     * The trader profile of a store account, by the user's id.
     */
    public function findTraderProfile(int $userId): TraderProfile
    {
        $user = $this->findStoreUser($userId);

        return $user->traderProfile()->firstOrFail()->setRelation('user', $user);
    }

    /**
     * Whether another, blocked account has this user's phone.
     */
    public function phoneMatchesBlocked(User $user): bool
    {
        return $user->phone !== null && User::query()
            ->where('phone', $user->phone)
            ->whereKeyNot($user->id)
            ->where('status', UserStatus::Blocked)
            ->exists();
    }

    /**
     * @param  Builder<User>  $query
     * @return Builder<User>
     */
    private function withOrderTotals(Builder $query): Builder
    {
        return $query
            ->withCount('orders')
            ->withSum(['orders as confirmed_total' => fn ($orders) => $orders->whereIn('status', self::CONFIRMED_STATUSES)], DB::raw(Order::GOODS_SQL));
    }

    /**
     * Name, email or phone (a local phone is normalized to +963…).
     *
     * @param  Builder<User>  $query
     */
    private function matchPerson(Builder $query, string $q): void
    {
        $q = trim($q);

        $query->where('name', 'like', '%'.$q.'%')
            ->orWhere('email', 'like', '%'.mb_strtolower($q).'%');
        self::orWherePhoneMatches($query, $q);
    }

    /**
     * Adds "or this phone" when the text looks like one (a local phone is normalized to +963…).
     *
     * @param  Builder<User>  $query
     */
    public static function orWherePhoneMatches(Builder $query, string $q): void
    {
        if (preg_match('/^[\d\s+\-().]{3,}$/', $q) === 1) {
            $query->orWhere('phone', 'like', '%'.ltrim(Phone::normalize($q), '+').'%')
                ->orWhere('phone', 'like', '%'.preg_replace('/\D/', '', $q).'%');
        }
    }
}
