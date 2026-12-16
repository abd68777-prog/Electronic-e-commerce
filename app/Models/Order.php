<?php

namespace App\Models;

use App\Enums\CouponType;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentMethod;
use Database\Factories\OrderFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Smartlife\Locations\Models\Governorate;

class Order extends Model
{
    /** @use HasFactory<OrderFactory> */
    use HasFactory;

    /**
     * Order numbers are SL- followed by 10000 + id, assigned right after the insert.
     */
    protected static function booted(): void
    {
        static::created(function (Order $order): void {
            $order->number = 'SL-'.(10000 + $order->id);
            $order->saveQuietly();
        });
    }

    public const GOODS_SQL = '(orders.total - COALESCE(orders.delivery_fee, 0))';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'number',
        'user_id',
        'type',
        'status',
        'payment_method',
        'customer_name',
        'customer_phone',
        'customer_email',
        'governorate_id',
        'governorate_name',
        'district_id',
        'district_name',
        'district_other',
        'address_line',
        'preferred_place',
        'notes',
        'lat',
        'lng',
        'subtotal',
        'discount_total',
        'delivery_fee',
        'total',
        'exchange_rate',
        'coupon_id',
        'coupon_code',
        'coupon_type',
        'coupon_pct',
        'coupon_amount',
        'coupon_max_discount',
        'idempotency_key',
        'cancelled_by',
        'cancel_reason',
        'is_fraud',
        'submitted_at',
    ];

    /**
     * The order without its delivery fee: what sales and customer totals count (the owner's
     * decision, REQ13). GOODS_SQL is the same in SQL.
     */
    public function goodsTotal(): string
    {
        return bcsub($this->total, $this->delivery_fee ?? '0', 2);
    }

    /**
     * What the coupon was when the order was placed. Orders before REQ13 have only a percentage.
     *
     * @return array{type: string, pct: ?string, amount: ?string, max_discount: ?string}
     */
    public function couponTerms(): array
    {
        return [
            'type' => ($this->coupon_type ?? CouponType::Pct)->value,
            'pct' => $this->coupon_pct,
            'amount' => $this->coupon_amount,
            'max_discount' => $this->coupon_max_discount,
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => OrderType::class,
            'status' => OrderStatus::class,
            'payment_method' => PaymentMethod::class,
            'district_other' => 'boolean',
            'lat' => 'decimal:7',
            'lng' => 'decimal:7',
            'subtotal' => 'decimal:2',
            'discount_total' => 'decimal:2',
            'delivery_fee' => 'decimal:2',
            'total' => 'decimal:2',
            'exchange_rate' => 'decimal:2',
            'coupon_type' => CouponType::class,
            'coupon_pct' => 'decimal:2',
            'coupon_amount' => 'decimal:2',
            'coupon_max_discount' => 'decimal:2',
            'is_fraud' => 'boolean',
            'submitted_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Governorate, $this>
     */
    public function governorate(): BelongsTo
    {
        return $this->belongsTo(Governorate::class);
    }

    /**
     * @return BelongsTo<Coupon, $this>
     */
    public function coupon(): BelongsTo
    {
        return $this->belongsTo(Coupon::class);
    }

    /**
     * @return HasMany<OrderItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    /**
     * @return HasMany<OrderStatusHistory, $this>
     */
    public function statusHistory(): HasMany
    {
        return $this->hasMany(OrderStatusHistory::class)->orderBy('id');
    }

    /**
     * @return HasMany<OrderNote, $this>
     */
    public function notes(): HasMany
    {
        return $this->hasMany(OrderNote::class);
    }

    /**
     * @return HasMany<PaymentReceipt, $this>
     */
    public function receipts(): HasMany
    {
        return $this->hasMany(PaymentReceipt::class);
    }

    /**
     * @return HasOne<CouponUsage, $this>
     */
    public function couponUsage(): HasOne
    {
        return $this->hasOne(CouponUsage::class);
    }
}
