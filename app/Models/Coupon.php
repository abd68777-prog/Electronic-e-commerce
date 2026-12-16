<?php

namespace App\Models;

use App\Enums\CouponAppliesTo;
use App\Enums\CouponScope;
use App\Enums\CouponType;
use Database\Factories\CouponFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Coupon extends Model
{
    /** @use HasFactory<CouponFactory> */
    use HasFactory;

    /** @var array<string, string> The column defaults, for a coupon not read back yet. */
    protected $attributes = ['type' => 'pct', 'applies_to' => 'retail'];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'code',
        'type',
        'pct',
        'amount',
        'max_discount',
        'starts_at',
        'ends_at',
        'max_uses',
        'uses_count',
        'once_per_customer',
        'min_subtotal',
        'scope',
        'applies_to',
        'category_id',
        'is_active',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => CouponType::class,
            'pct' => 'decimal:2',
            'amount' => 'decimal:2',
            'max_discount' => 'decimal:2',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'max_uses' => 'integer',
            'uses_count' => 'integer',
            'once_per_customer' => 'boolean',
            'min_subtotal' => 'decimal:2',
            'scope' => CouponScope::class,
            'applies_to' => CouponAppliesTo::class,
            'is_active' => 'boolean',
        ];
    }

    /**
     * Coupon codes are stored in upper case.
     *
     * @return Attribute<string, string>
     */
    protected function code(): Attribute
    {
        return Attribute::make(set: fn (string $value): string => mb_strtoupper(trim($value)));
    }

    /**
     * @return BelongsTo<Category, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /**
     * @return HasMany<Order, $this>
     */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /**
     * @return HasMany<CouponUsage, $this>
     */
    public function usages(): HasMany
    {
        return $this->hasMany(CouponUsage::class);
    }
}
