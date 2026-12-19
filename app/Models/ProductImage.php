<?php

namespace App\Models;

use Database\Factories\ProductImageFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class ProductImage extends Model
{
    /** @use HasFactory<ProductImageFactory> */
    use HasFactory;

    /**
     * The values a picture belongs to are needed wherever a picture is chosen for a combination.
     *
     * @var list<string>
     */
    protected $with = ['values:id'];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'product_id',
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
     * The combination the picture shows (REQ15): at most one value per option type. None is a
     * general picture.
     *
     * @return BelongsToMany<OptionValue, $this>
     */
    public function values(): BelongsToMany
    {
        return $this->belongsToMany(OptionValue::class, 'product_image_values');
    }

    /**
     * @return list<int>
     */
    public function valueIds(): array
    {
        return collect($this->values->modelKeys())->map(fn ($id): int => (int) $id)->sort()->values()->all();
    }

    /**
     * The picture of a combination: among the pictures whose values are all in it, the one with
     * the most values (the red 55" before the red), then the first by sort; else the first general
     * picture; else the first picture.
     *
     * @param  Collection<int, ProductImage>  $images  In their sort order
     * @param  list<int>  $valueIds  The combination's values
     */
    public static function pickFor(Collection $images, array $valueIds): ?self
    {
        $matching = $images
            ->filter(fn (self $image) => $image->valueIds() !== [] && array_diff($image->valueIds(), $valueIds) === [])
            ->sortByDesc(fn (self $image) => count($image->valueIds()));

        return $matching->first()
            ?? $images->first(fn (self $image) => $image->valueIds() === [])
            ?? $images->first();
    }
}
