<?php

namespace App\Services\Catalog;

use App\Enums\AuditType;
use App\Enums\VariantStatus;
use App\Exceptions\ApiException;
use App\Models\Category;
use App\Models\Product;
use App\Models\Variant;
use App\Services\AuditLogger;
use App\Services\HtmlSanitizer;
use App\Services\ProductDisplayService;
use App\Support\SearchNormalizer;
use App\Support\Slug;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Admin products: create, edit, delete, duplicate and show/hide. Every change ends with
 * ProductDisplayService::recompute, which alone writes the derived display columns.
 */
class ProductService
{
    /** The sizes a product image is stored in: {path_base}-{size}.webp on the public disk. */
    public const IMAGE_SIZES = ['sm', 'md', 'lg'];

    /** Columns ProductDisplayService derives; they are not audited. */
    public const DERIVED = [
        'search_text', 'display_variant_id', 'display_retail_price', 'display_compare_at_price',
        'display_wholesale_price', 'is_available', 'is_publishable', 'published_at',
    ];

    public function __construct(
        private readonly ProductDisplayService $display,
        private readonly HtmlSanitizer $sanitizer,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * The admin list, newest first, with what the list item needs and no N+1.
     *
     * @param  array{category_id?: int, brand_id?: int, is_visible?: bool, is_available?: bool, pending_pricing?: bool, incomplete?: bool, q?: string}  $filters
     * @return Builder<Product>
     */
    public function listQuery(array $filters): Builder
    {
        return Product::query()
            ->with(['category:id,name_ar,name_en', 'brand:id,name_ar,name_en', 'images' => fn ($query) => $query->processed()->limit(1)])
            ->withCount([
                'images' => fn ($query) => $query->processed(),
                'activeVariants as active_variants_count',
                'activeVariants as priced_variants_count' => fn ($query) => $query->whereNotNull('retail_price'),
            ])
            ->addSelect(['single_variant_id' => Variant::query()
                ->select('id')
                ->whereColumn('variants.product_id', 'products.id')
                ->where('status', VariantStatus::Active)
                ->orderBy('sort')
                ->limit(1),
            ])
            ->when(isset($filters['category_id']), fn ($query) => $query->where('category_id', $filters['category_id']))
            ->when(isset($filters['brand_id']), fn ($query) => $query->where('brand_id', $filters['brand_id']))
            ->when(isset($filters['is_visible']), fn ($query) => $query->where('is_visible', $filters['is_visible']))
            ->when(isset($filters['is_available']), fn ($query) => $query->where('is_available', $filters['is_available']))
            ->when($filters['pending_pricing'] ?? false, fn ($query) => $query->whereHas('activeVariants', fn ($variant) => $variant->whereNull('retail_price')))
            ->when($filters['incomplete'] ?? false, fn ($query) => $query->where('is_publishable', false))
            ->when(filled($filters['q'] ?? null), function ($query) use ($filters): void {
                $query->where(function ($match) use ($filters): void {
                    // Every word of the normalized query (including a model number's joined form) must appear.
                    $match->where(function ($text) use ($filters): void {
                        foreach (explode(' ', SearchNormalizer::normalize($filters['q'])) as $word) {
                            $text->where('search_text', 'like', '%'.$word.'%');
                        }
                    });

                    // A scanned barcode finds its product, archived variants included.
                    $code = trim($filters['q']);
                    if (preg_match(VariantService::BARCODE_PATTERN, $code) === 1) {
                        $match->orWhereHas('variants', fn ($variant) => $variant->where('barcode', $code));
                    }
                });
            })
            ->latest('id');
    }

    /**
     * Creates a hidden product with one unpriced `default` variant, so products with and
     * without options go through the same path.
     *
     * @param  array<string, mixed>  $data  Validated AdminProductInput
     */
    public function create(array $data): Product
    {
        $this->assertLeafCategory($data['category_id']);

        $product = DB::transaction(function () use ($data): Product {
            $product = new Product($this->attributes($data));
            $product->slug = $data['slug'] ?? Slug::unique('products', [$data['name_en'] ?? null, $data['name_ar']], 'product');
            $product->is_visible = false;
            $product->search_text = '';
            $product->save();
            $this->audit->logCreated(AuditType::Product, 'product.created', $product, self::DERIVED);

            $product->variants()->create(['combination_key' => 'default', 'retail_price' => null, 'status' => VariantStatus::Active]);

            $this->display->recompute($product);

            return $product;
        });

        return $product;
    }

    /**
     * @param  array<string, mixed>  $data  Validated AdminProductInput (any subset)
     */
    public function update(Product $product, array $data): Product
    {
        if (isset($data['category_id']) && $data['category_id'] !== $product->category_id) {
            $this->assertLeafCategory($data['category_id']);
        }

        DB::transaction(function () use ($product, $data): void {
            $product->fill($this->attributes($data));

            if (array_key_exists('slug', $data)) {
                $product->slug = $data['slug'] ?? Slug::unique('products', [$product->name_en, $product->name_ar], 'product', $product->id);
            }

            $product->save();
            $this->audit->logChanges(AuditType::Product, 'product.updated', $product, null, self::DERIVED);
            $this->display->recompute($product);
        });

        return $product;
    }

    /**
     * Saves the visibility even when a publishing requirement is missing: the product then stays
     * out of the store and missing_requirements says why.
     */
    public function setVisibility(Product $product, bool $visible): Product
    {
        DB::transaction(function () use ($product, $visible): void {
            $product->forceFill(['is_visible' => $visible])->save();
            $this->audit->logChanges(AuditType::Product, 'product.visibility_changed', $product, ['is_visible']);
            $this->display->recompute($product);
        });

        return $product;
    }

    /**
     * A product that is in any order cannot be deleted (hide it instead). Otherwise it goes with
     * its variants, images and their files.
     */
    public function delete(Product $product): void
    {
        if ($product->orderItems()->exists()) {
            throw ApiException::make('IN_USE', 409);
        }

        $images = $product->images()->get(['path_base', 'original_path']);

        DB::transaction(function () use ($product): void {
            $product->delete();
            $this->audit->logDeleted(AuditType::Product, 'product.deleted', $product, [...self::DERIVED, 'description_ar', 'description_en']);
        });

        foreach ($images as $image) {
            $this->deleteImageFiles($image->path_base);

            if ($image->original_path !== null) {
                Storage::disk('local')->delete($image->original_path);
            }
        }
    }

    /**
     * Copies the product with every field, option type, variant (with prices, without barcodes)
     * and processed image (the files too). The copy is hidden and named "… (نسخة)" / "… (copy)" with a "-copy" slug.
     */
    public function duplicate(Product $source): Product
    {
        $source->load(['variants.values', 'images' => fn ($query) => $query->processed()]);
        $copiedFiles = [];

        try {
            $copy = DB::transaction(function () use ($source, &$copiedFiles): Product {
                $copy = $source->replicate([
                    'slug', 'is_visible', 'published_at', 'display_variant_id', 'display_retail_price',
                    'display_compare_at_price', 'display_wholesale_price', 'is_available', 'is_publishable',
                ]);
                $copy->name_ar = Str::limit($source->name_ar.' (نسخة)', 200, '');
                $copy->name_en = $source->name_en === null ? null : Str::limit($source->name_en.' (copy)', 200, '');
                $copy->slug = Slug::unique('products', [$source->slug.'-copy'], 'product');
                $copy->is_visible = false;
                $copy->save();
                $this->audit->log(AuditType::Product, 'product.duplicated', $copy, null, ['source_id' => $source->id, 'name_ar' => $copy->name_ar, 'slug' => $copy->slug]);

                foreach ($source->optionTypes()->get() as $type) {
                    $copy->optionTypes()->attach($type->id, ['position' => $type->pivot->position]);
                }

                foreach ($source->variants as $variant) {
                    // Barcodes are unique, so the copy's variants have none (T18R decision 9).
                    $newVariant = $variant->replicate(['barcode']);
                    $newVariant->product_id = $copy->id;
                    $newVariant->save();
                    $newVariant->values()->attach($variant->values->modelKeys());
                }

                foreach ($source->images as $image) {
                    $pathBase = "products/{$copy->id}/".Str::uuid();
                    $this->copyImageFiles($image->path_base, $pathBase);
                    $copiedFiles[] = $pathBase;

                    $newImage = $image->replicate();
                    $newImage->product_id = $copy->id;
                    $newImage->path_base = $pathBase;
                    $newImage->save();
                }

                $this->display->recompute($copy);

                return $copy;
            });
        } catch (\Throwable $exception) {
            array_walk($copiedFiles, fn (string $pathBase) => $this->deleteImageFiles($pathBase));

            throw $exception;
        }

        return $copy;
    }

    /**
     * A product belongs to the lowest level: a subcategory, or a main category without
     * subcategories. Otherwise VALIDATION_FAILED on category_id.
     */
    private function assertLeafCategory(int $categoryId): void
    {
        if (Category::query()->where('parent_id', $categoryId)->exists()) {
            throw ValidationException::withMessages(['category_id' => __('catalog.category_not_leaf')]);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function attributes(array $data): array
    {
        foreach (['description_ar', 'description_en'] as $field) {
            if (array_key_exists($field, $data)) {
                $data[$field] = $this->sanitizer->clean($data[$field]);
            }
        }

        unset($data['slug']);

        return $data;
    }

    private function copyImageFiles(string $from, string $to): void
    {
        $disk = Storage::disk('public');

        foreach (self::IMAGE_SIZES as $size) {
            if ($disk->exists("{$from}-{$size}.webp")) {
                $disk->copy("{$from}-{$size}.webp", "{$to}-{$size}.webp");
            }
        }
    }

    private function deleteImageFiles(string $pathBase): void
    {
        Storage::disk('public')->delete(array_map(fn (string $size) => "{$pathBase}-{$size}.webp", self::IMAGE_SIZES));
    }
}
