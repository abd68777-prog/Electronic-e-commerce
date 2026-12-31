<?php

namespace App\Models;

use App\Enums\VariantStatus;
use App\Models\Concerns\Translatable;
use Database\Factories\ProductFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Product extends Model
{
    /** @use HasFactory<ProductFactory> */
    use HasFactory, Translatable;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'category_id',
        'brand_id',
        'name_ar',
        'name_en',
        'slug',
        'model_number',
        'video_url',
        'description_ar',
        'description_en',
        'warranty_ar',
        'warranty_en',
        'is_featured',
        'featured_sort',
        'is_offer',
        'is_visible',
        'wholesale_excluded',
        'wholesale_min_qty',
        'seo_title_ar',
        'seo_title_en',
        'seo_desc_ar',
        'seo_desc_en',
        'search_text',
        'display_variant_id',
        'display_retail_price',
        'display_compare_at_price',
        'display_wholesale_price',
        'is_available',
        'coming_soon',
        'is_publishable',
        'published_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_featured' => 'boolean',
            'featured_sort' => 'integer',
            'is_offer' => 'boolean',
            'is_visible' => 'boolean',
            'wholesale_excluded' => 'boolean',
            'wholesale_min_qty' => 'integer',
            'display_retail_price' => 'decimal:2',
            'display_compare_at_price' => 'decimal:2',
            'display_wholesale_price' => 'decimal:2',
            'is_available' => 'boolean',
            'coming_soon' => 'boolean',
            'is_publishable' => 'boolean',
            'published_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Category, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /**
     * @return BelongsTo<Brand, $this>
     */
    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    /**
     * @return HasMany<Variant, $this>
     */
    public function variants(): HasMany
    {
        return $this->hasMany(Variant::class);
    }

    /**
     * @return HasMany<Variant, $this>
     */
    public function activeVariants(): HasMany
    {
        return $this->hasMany(Variant::class)->where('status', VariantStatus::Active);
    }

    /**
     * @return BelongsTo<Variant, $this>
     */
    public function displayVariant(): BelongsTo
    {
        return $this->belongsTo(Variant::class, 'display_variant_id');
    }

    /**
     * @return HasMany<ProductImage, $this>
     */
    public function images(): HasMany
    {
        return $this->hasMany(ProductImage::class)->orderBy('sort')->orderBy('id');
    }

    /**
     * The product's face: the picture of the display variant's combination (ProductImage::pickFor).
     * Needs displayVariant.values and the processed images loaded.
     */
    public function displayImage(): ?ProductImage
    {
        return ProductImage::pickFor($this->images, $this->displayVariant?->values->modelKeys() ?? []);
    }

    /**
     * What the store says: only a product with nothing available can be "coming soon" (REQ22).
     */
    public function isComingSoon(): bool
    {
        return $this->coming_soon && ! $this->is_available;
    }

    /**
     * @return BelongsToMany<OptionType, $this>
     */
    public function optionTypes(): BelongsToMany
    {
        return $this->belongsToMany(OptionType::class, 'product_option_types')->withPivot('position')->orderByPivot('position');
    }

    /**
     * @return HasMany<OrderItem, $this>
     */
    public function orderItems(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    /**
     * Products a customer can see: visible, publishable, in a visible category whose parent
     * (if any) is visible too. Every store query starts here.
     *
     * @param  Builder<Product>  $query
     */
    #[Scope]
    protected function visibleInStore(Builder $query): void
    {
        $query->where('products.is_visible', true)
            ->where('products.is_publishable', true)
            ->whereHas('category', function (Builder $category): void {
                $category->where('is_visible', true)->where(function (Builder $level): void {
                    $level->whereNull('parent_id')->orWhereHas('parent', fn (Builder $parent) => $parent->where('is_visible', true));
                });
            });
    }
}
