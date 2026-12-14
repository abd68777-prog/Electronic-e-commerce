<?php

namespace App\Models;

use App\Enums\PriceType;
use App\Models\Concerns\Translatable;
use Database\Factories\OrderItemFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderItem extends Model
{
    /** @use HasFactory<OrderItemFactory> */
    use HasFactory, Translatable;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'order_id',
        'variant_id',
        'product_id',
        'product_name_ar',
        'product_name_en',
        'product_slug',
        'variant_label_ar',
        'variant_label_en',
        'image_path',
        'price_type',
        'unit_price',
        'qty',
        'stock_taken',
        'line_total',
        'coupon_eligible',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'price_type' => PriceType::class,
            'unit_price' => 'decimal:2',
            'qty' => 'integer',
            'stock_taken' => 'integer',
            'line_total' => 'decimal:2',
            'coupon_eligible' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * @return BelongsTo<Variant, $this>
     */
    public function variant(): BelongsTo
    {
        return $this->belongsTo(Variant::class);
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
