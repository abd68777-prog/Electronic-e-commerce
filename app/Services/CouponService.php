<?php

namespace App\Services;

use App\Enums\AuditType;
use App\Enums\CartLineStatus;
use App\Enums\CouponAppliesTo;
use App\Enums\CouponScope;
use App\Enums\CouponType;
use App\Enums\CouponUsageStatus;
use App\Enums\PriceType;
use App\Exceptions\ApiException;
use App\Models\Category;
use App\Models\Coupon;
use App\Models\CouponUsage;
use App\Models\Order;
use App\Models\User;
use App\Models\Variant;
use App\Services\Pricing\CouponResult;
use App\Services\Pricing\PricedCart;
use App\Services\Pricing\PricedLine;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Coupons: the admin CRUD, and the check and discount used by the checkout quote (T18) and the
 * order (T19 reserves a use, T20 returns it on cancellation). A coupon takes a percentage (capped by
 * max_discount) or a fixed amount, off retail prices only or off wholesale prices too (REQ13).
 */
class CouponService
{
    /** Fields an admin can still change once a coupon has been used. */
    public const EDITABLE_AFTER_USE = ['is_active', 'ends_at', 'max_uses'];

    private const DECIMALS = ['pct', 'amount', 'max_discount', 'min_subtotal'];

    private const WORK_SCALE = 10;

    public function __construct(private readonly PricingService $pricing, private readonly AuditLogger $audit) {}

    /**
     * @param  array{q?: ?string, is_active?: bool}  $filters
     * @return Builder<Coupon>
     */
    public function listQuery(array $filters): Builder
    {
        return Coupon::query()
            ->with('category')
            ->withSum($this->discountSum(), 'discount_total')
            ->when(filled($filters['q'] ?? null), fn (Builder $query) => $query->where('code', 'like', '%'.addcslashes(mb_strtoupper(trim($filters['q'])), '%_\\').'%'))
            ->when(isset($filters['is_active']), fn (Builder $query) => $query->where('is_active', $filters['is_active']))
            ->orderByDesc('created_at')
            ->orderByDesc('id');
    }

    /**
     * The coupon with its category and discount_total: what it took off confirmed orders.
     */
    public function present(Coupon $coupon): Coupon
    {
        return $coupon->load('category')->loadSum($this->discountSum(), 'discount_total');
    }

    /**
     * Whether no other coupon has this code, for the form; saving still checks it.
     */
    public function isCodeAvailable(string $code, ?int $exceptId): bool
    {
        return ! Coupon::query()
            ->where('code', mb_strtoupper(trim($code)))
            ->when($exceptId !== null, fn (Builder $query) => $query->whereKeyNot($exceptId))
            ->exists();
    }

    /**
     * @return array<string, \Closure>
     */
    private function discountSum(): array
    {
        return ['orders as discount_total' => fn (Builder $orders) => $orders->whereIn('status', CustomerService::CONFIRMED_STATUSES)];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): Coupon
    {
        $coupon = DB::transaction(function () use ($data): Coupon {
            $coupon = Coupon::query()->create($this->normalize($data));
            $this->audit->logCreated(AuditType::Coupon, 'coupon.created', $coupon);

            return $coupon;
        });

        return $this->present($coupon->refresh());
    }

    /**
     * Once used, only is_active, ends_at and max_uses may change: another field sent with a new value
     * is VALIDATION_FAILED on that field. max_uses cannot go below the uses so far.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(Coupon $coupon, array $data): Coupon
    {
        $data = $this->normalize($data, $coupon);

        if ($this->isUsed($coupon)) {
            $errors = [];

            foreach (array_diff(array_keys($data), self::EDITABLE_AFTER_USE) as $field) {
                if (! $this->sameValue($coupon, $field, $data[$field])) {
                    $errors[$field] = __('coupons.locked_after_use');
                }
            }

            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }
        }

        if (array_key_exists('max_uses', $data) && $data['max_uses'] !== null && $data['max_uses'] < $coupon->uses_count) {
            throw ValidationException::withMessages(['max_uses' => __('coupons.max_uses_below_uses', ['uses' => $coupon->uses_count])]);
        }

        $startsAt = array_key_exists('starts_at', $data) ? $data['starts_at'] : $coupon->starts_at;
        $endsAt = array_key_exists('ends_at', $data) ? $data['ends_at'] : $coupon->ends_at;

        if ($startsAt !== null && $endsAt !== null && Carbon::parse($endsAt)->lessThanOrEqualTo(Carbon::parse($startsAt))) {
            throw ValidationException::withMessages(['ends_at' => __('coupons.ends_before_starts')]);
        }

        DB::transaction(function () use ($coupon, $data): void {
            $coupon->update($data);
            $this->audit->logChanges(AuditType::Coupon, 'coupon.updated', $coupon);
        });

        return $this->present($coupon);
    }

    /**
     * A coupon that was ever used is kept (turn it off instead): 409 IN_USE.
     */
    public function delete(Coupon $coupon): void
    {
        if ($coupon->usages()->exists()) {
            throw ApiException::make('IN_USE', 409);
        }

        DB::transaction(function () use ($coupon): void {
            $coupon->delete();
            $this->audit->logDeleted(AuditType::Coupon, 'coupon.deleted', $coupon);
        });
    }

    /**
     * @return HasMany<CouponUsage, Coupon>
     */
    public function usagesQuery(Coupon $coupon): HasMany
    {
        return $coupon->usages()->with(['order', 'user'])->orderByDesc('created_at')->orderByDesc('id');
    }

    /**
     * Checks a coupon against a priced cart, in this order: not_found, inactive_period, exhausted,
     * already_used, traders_not_allowed, no_eligible_items, min_subtotal (COUPON_INVALID, 422).
     *
     * Eligible lines: ok, in the coupon's category (or one of its subcategories) for a category
     * coupon, and either retail without a compare-at price, or wholesale when applies_to is all. An
     * approved trader can only use a coupon that applies to all. min_subtotal is checked on the
     * eligible total. See discount() for the amount.
     */
    public function evaluate(string $code, ?User $user, PricedCart $cart, ?Coupon $coupon = null): CouponResult
    {
        $coupon ??= Coupon::query()->where('code', mb_strtoupper(trim($code)))->first();

        if ($coupon === null) {
            throw self::invalid('not_found');
        }

        $now = now();

        if (! $coupon->is_active || ($coupon->starts_at !== null && $now->lessThan($coupon->starts_at)) || ($coupon->ends_at !== null && $now->greaterThan($coupon->ends_at))) {
            throw self::invalid('inactive_period');
        }

        if ($coupon->max_uses !== null && $coupon->uses_count >= $coupon->max_uses) {
            throw self::invalid('exhausted');
        }

        if ($coupon->once_per_customer && $user !== null && $coupon->usages()->where('user_id', $user->id)->where('status', CouponUsageStatus::Active)->exists()) {
            throw self::invalid('already_used');
        }

        if ($coupon->applies_to === CouponAppliesTo::Retail && $this->pricing->isApprovedTrader($user)) {
            throw self::invalid('traders_not_allowed');
        }

        $eligible = $this->eligibleLines($coupon, $cart);

        if ($eligible === []) {
            throw self::invalid('no_eligible_items');
        }

        $eligibleTotal = '0.00';

        foreach ($eligible as $line) {
            $eligibleTotal = bcadd($eligibleTotal, $line->lineTotal, 2);
        }

        if ($coupon->min_subtotal !== null && bccomp($eligibleTotal, $coupon->min_subtotal, 2) < 0) {
            throw self::invalid('min_subtotal', ['min_subtotal' => $coupon->min_subtotal]);
        }

        return new CouponResult($coupon, array_map(fn ($line) => $line->variantId, $eligible), $this->discount($coupon, $eligibleTotal));
    }

    /**
     * A percentage of the eligible total, rounded with Money::round and at most max_discount; or the
     * fixed amount as it is. Never more than the eligible total.
     */
    private function discount(Coupon $coupon, string $eligibleTotal): string
    {
        if ($coupon->type === CouponType::Fixed) {
            return self::least($coupon->amount, $eligibleTotal);
        }

        $discount = Money::round(bcdiv(bcmul($eligibleTotal, $coupon->pct, self::WORK_SCALE), '100', self::WORK_SCALE));

        return self::least($coupon->max_discount === null ? $discount : self::least($discount, $coupon->max_discount), $eligibleTotal);
    }

    private static function least(string $a, string $b): string
    {
        return bccomp($a, $b, 2) <= 0 ? $a : $b;
    }

    /**
     * Reserves one use for an order, inside the caller's transaction (T19): locks the coupon row,
     * checks it again, counts the use and records it as active. Two orders racing for the last use
     * are serialized by the lock; the second one gets exhausted.
     */
    public function reserve(string $code, User $user, PricedCart $cart, Order $order): CouponResult
    {
        return DB::transaction(function () use ($code, $user, $cart, $order): CouponResult {
            $coupon = Coupon::query()->where('code', mb_strtoupper(trim($code)))->lockForUpdate()->first();
            $result = $this->evaluate($code, $user, $cart, $coupon);

            $coupon->increment('uses_count');
            CouponUsage::query()->create([
                'coupon_id' => $coupon->id,
                'user_id' => $user->id,
                'order_id' => $order->id,
                'status' => CouponUsageStatus::Active,
            ]);

            return $result;
        });
    }

    /**
     * Returns the coupon use of a cancelled order (T20). Does nothing when there is no active use.
     */
    public function release(Order $order): void
    {
        DB::transaction(function () use ($order): void {
            $usage = CouponUsage::query()->where('order_id', $order->id)->lockForUpdate()->first();

            if ($usage === null || $usage->status !== CouponUsageStatus::Active) {
                return;
            }

            $coupon = Coupon::query()->whereKey($usage->coupon_id)->lockForUpdate()->firstOrFail();
            $usage->update(['status' => CouponUsageStatus::Returned]);

            if ($coupon->uses_count > 0) {
                $coupon->decrement('uses_count');
            }
        });
    }

    /**
     * @return list<PricedLine>
     */
    private function eligibleLines(Coupon $coupon, PricedCart $cart): array
    {
        $lines = array_values(array_filter($cart->lines, fn ($line) => $line->status === CartLineStatus::Ok
            && ($line->priceType === PriceType::Retail || $coupon->applies_to === CouponAppliesTo::All)));

        if ($lines === []) {
            return [];
        }

        $variants = Variant::query()->with('product')->whereKey(array_map(fn ($line) => $line->variantId, $lines))->get()->keyBy('id');
        $categoryIds = null;

        if ($coupon->scope === CouponScope::Category) {
            $categoryIds = Category::query()->where('parent_id', $coupon->category_id)->pluck('id')->push($coupon->category_id)->all();
        }

        return array_values(array_filter($lines, function ($line) use ($variants, $categoryIds): bool {
            $variant = $variants->get($line->variantId);

            if ($variant === null || ($line->priceType === PriceType::Retail && isset($this->pricing->priceForVariant($variant, false)['compare_at_price']))) {
                return false;
            }

            return $categoryIds === null || in_array($variant->product->category_id, $categoryIds, true);
        }));
    }

    private function isUsed(Coupon $coupon): bool
    {
        return $coupon->uses_count > 0 || $coupon->usages()->exists();
    }

    private function sameValue(Coupon $coupon, string $field, mixed $value): bool
    {
        $current = $coupon->getAttribute($field);

        return match (true) {
            $current instanceof \BackedEnum => $current->value === ($value instanceof \BackedEnum ? $value->value : $value),
            $current === null || $value === null => $current === $value,
            $current instanceof \DateTimeInterface => Carbon::instance($current)->equalTo($value),
            in_array($field, self::DECIMALS, true) => bccomp((string) $current, (string) $value, 2) === 0,
            default => (string) (is_bool($current) ? (int) $current : $current) === (string) (is_bool($value) ? (int) $value : $value),
        };
    }

    /**
     * Upper-case code, only the fields of the coupon's type, UTC dates (an ISO string with its zone; without one, Damascus time), and no
     * category for a coupon on everything.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function normalize(array $data, ?Coupon $coupon = null): array
    {
        if (array_key_exists('code', $data)) {
            $data['code'] = mb_strtoupper(trim((string) $data['code']));
        }

        foreach (['starts_at', 'ends_at'] as $field) {
            if (array_key_exists($field, $data) && $data[$field] !== null) {
                $data[$field] = Carbon::parse($data[$field], 'Asia/Damascus')->utc();
            }
        }

        foreach (self::DECIMALS as $field) {
            if (array_key_exists($field, $data) && $data[$field] !== null) {
                $data[$field] = Money::format((string) $data[$field]);
            }
        }

        // A fixed coupon has no percentage or cap, and a percentage has no amount.
        if ($coupon === null || array_intersect_key($data, array_flip(['type', 'pct', 'amount', 'max_discount'])) !== []) {
            $isFixed = ($data['type'] ?? $coupon?->type->value ?? CouponType::Pct->value) === CouponType::Fixed->value;
            $data = [...$data, ...($isFixed ? ['pct' => null, 'max_discount' => null] : ['amount' => null])];
        }

        $scope = $data['scope'] ?? $coupon?->scope?->value ?? CouponScope::All->value;

        if (($scope instanceof CouponScope ? $scope : CouponScope::from($scope)) === CouponScope::All && (array_key_exists('scope', $data) || $coupon === null)) {
            $data['category_id'] = null;
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private static function invalid(string $reason, array $details = []): ApiException
    {
        return ApiException::make('COUPON_INVALID', 422, ['reason' => $reason, ...$details]);
    }
}
