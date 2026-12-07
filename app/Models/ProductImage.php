<?php

namespace App\Models;

use Database\Factories\ProductImageFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductImage extends Model
{
    /** @use HasFactory<ProductImageFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'product_id',
        'option_value_id',
        'path_base',
        'original_path',
        'width',
        'height',
        'sort',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'width' => 'integer',
            'height' => 'integer',
            'sort' => 'integer',
        ];
    }

    /**
     * True until ProcessProductImage has written the three WebP sizes.
     */
    public function isProcessing(): bool
    {
        return $this->original_path !== null;
    }

    /**
     * Images whose WebP sizes exist; only these count and show anywhere.
     *
     * @param  Builder<ProductImage>  $query
     */
    #[Scope]
    protected function processed(Builder $query): void
    {
        $query->whereNull('product_images.original_path');
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * @return BelongsTo<OptionValue, $this>
     */
    public function optionValue(): BelongsTo
    {
        return $this->belongsTo(OptionValue::class);
    }
}
