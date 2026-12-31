<?php

namespace App\Models;

use App\Models\Concerns\Translatable;
use Database\Factories\CategoryFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Category extends Model
{
    /** @use HasFactory<CategoryFactory> */
    use HasFactory, Translatable;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'parent_id',
        'name_ar',
        'name_en',
        'slug',
        'image_path',
        'icon',
        'sort',
        'is_visible',
        'wholesale_discount_pct',
        'wholesale_min_qty',
        'seo_title_ar',
        'seo_title_en',
        'seo_desc_ar',
        'seo_desc_en',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sort' => 'integer',
            'is_visible' => 'boolean',
            'wholesale_discount_pct' => 'decimal:2',
            'wholesale_min_qty' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Category, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'parent_id');
    }

    /**
     * @return HasMany<Category, $this>
     */
    public function children(): HasMany
    {
        return $this->hasMany(Category::class, 'parent_id');
    }

    /**
     * @return HasMany<Product, $this>
     */
    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    /**
     * Coupons whose scope is this category.
     *
     * @return HasMany<Coupon, $this>
     */
    public function coupons(): HasMany
    {
        return $this->hasMany(Coupon::class);
    }
}
