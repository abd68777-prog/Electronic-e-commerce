<?php

namespace App\Models;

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
        'total',
        'exchange_rate',
        'coupon_id',
        'coupon_code',
        'coupon_pct',
        'idempotency_key',
        'cancelled_by',
        'cancel_reason',
        'is_fraud',
        'submitted_at',
    ];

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
            'total' => 'decimal:2',
            'exchange_rate' => 'decimal:2',
            'coupon_pct' => 'decimal:2',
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
