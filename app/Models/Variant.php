<?php

namespace App\Models;

use App\Enums\VariantStatus;
use Database\Factories\VariantFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Variant extends Model
{
    /** @use HasFactory<VariantFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'product_id',
        'combination_key',
        'barcode',
        'retail_price',
        'wholesale_price',
        'compare_at_price',
        'is_available',
        'stock_qty',
        'sort',
        'status',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'retail_price' => 'decimal:2',
            'wholesale_price' => 'decimal:2',
            'compare_at_price' => 'decimal:2',
            'is_available' => 'boolean',
            'stock_qty' => 'integer',
            'sort' => 'integer',
            'status' => VariantStatus::class,
        ];
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * @return BelongsToMany<OptionValue, $this>
     */
    public function values(): BelongsToMany
    {
        return $this->belongsToMany(OptionValue::class, 'variant_values');
    }

    /**
     * The value names in the order of their option type on the product, e.g. «أسود / 128GB», or
     * null without options. In English, a value without an English name keeps its Arabic one.
     * Needs values and product.optionTypes loaded.
     */
    public function optionLabel(string $locale): ?string
    {
        if ($this->values->isEmpty()) {
            return null;
        }

        $positions = $this->product->optionTypes->mapWithKeys(fn (OptionType $type) => [$type->id => (int) $type->pivot->position])->all();

        return $this->values
            ->sortBy(fn (OptionValue $value) => [$positions[$value->option_type_id] ?? PHP_INT_MAX, $value->option_type_id])
            ->map(fn (OptionValue $value) => $locale === 'en' && filled($value->label_en) ? $value->label_en : $value->label_ar)
            ->implode(' / ');
    }

    /**
     * The image of the variant's colour, else the first general image, else the first one.
     * Needs values and product.images loaded.
     */
    public function displayImage(): ?ProductImage
    {
        $images = $this->product->images;
        $valueIds = $this->values->modelKeys();

        return $images->first(fn (ProductImage $image) => in_array($image->option_value_id, $valueIds, true))
            ?? $images->firstWhere('option_value_id', null)
            ?? $images->first();
    }
}
