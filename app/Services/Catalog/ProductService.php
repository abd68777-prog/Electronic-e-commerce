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
use App\Services\Media\ProductImageFiles;
use App\Services\ProductDisplayService;
use App\Services\Storefront\RevalidateBuffer;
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
    /** The most products one bulk action takes. */
    public const BULK_MAX = 100;

    /** Columns ProductDisplayService derives; they are not audited. */
    public const DERIVED = [
        'search_text', 'display_variant_id', 'display_retail_price', 'display_compare_at_price',
        'display_wholesale_price', 'is_available', 'is_publishable', 'published_at',
    ];

    public function __construct(
        private readonly ProductDisplayService $display,
        private readonly HtmlSanitizer $sanitizer,
        private readonly AuditLogger $audit,
        private readonly ProductImageFiles $imageFiles,
        private readonly RevalidateBuffer $revalidate,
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
            // The stock of the active variants that track it; NULL when none does (REQ11).
            ->withSum('activeVariants as stock_qty', 'stock_qty')
            ->addSelect(['single_variant_id' => Variant::query()
                ->select('id')
                ->whereColumn('variants.product_id', 'products.id')
                ->where('status', VariantStatus::Active)
                ->orderBy('sort')
                ->limit(1),
            ])
            ->tap(fn (Builder $query) => $this->applyFilters($query, $filters))
            ->when(isset($filters['is_visible']), fn ($query) => $query->where('is_visible', $filters['is_visible']))
            ->when($filters['pending_pricing'] ?? false, fn ($query) => $query->whereHas('activeVariants', fn ($variant) => $variant->whereNull('retail_price')))
            ->when($filters['incomplete'] ?? false, fn ($query) => $query->where('is_publishable', false))
            ->latest('id');
    }

    /**
     * The counts on the list's tabs, for the same search, category, brand and availability (the tab
     * filters is_visible, pending_pricing and incomplete aside), in one query.
     *
     * @param  array{category_id?: int, brand_id?: int, is_available?: bool, q?: string}  $filters
     * @return array{all: int, visible: int, hidden: int, pending_pricing: int, incomplete: int}
     */
    public function tabCounts(array $filters): array
    {
        $query = Product::query()->tap(fn (Builder $query) => $this->applyFilters($query, $filters));
        $unpriced = Variant::query()
            ->selectRaw('1')
            ->whereColumn('variants.product_id', 'products.id')
            ->where('status', VariantStatus::Active)
            ->whereNull('retail_price');

        $row = $query->toBase()
            ->selectRaw('COUNT(*) as all_count')
            ->selectRaw('COALESCE(SUM(is_visible = 1), 0) as visible')
            ->selectRaw('COALESCE(SUM(is_visible = 0), 0) as hidden')
            ->selectRaw('COALESCE(SUM(EXISTS('.$unpriced->toSql().')), 0) as pending_pricing', $unpriced->getBindings())
            ->selectRaw('COALESCE(SUM(is_publishable = 0), 0) as incomplete')
            ->first();

        return [
            'all' => (int) $row->all_count,
            'visible' => (int) $row->visible,
            'hidden' => (int) $row->hidden,
            'pending_pricing' => (int) $row->pending_pricing,
            'incomplete' => (int) $row->incomplete,
        ];
    }

    /**
     * The filters shared by the list and its tab counts.
     *
     * @param  Builder<Product>  $query
     * @param  array<string, mixed>  $filters
     */
    private function applyFilters(Builder $query, array $filters): void
    {
        $query
            // A main category covers its subcategories, as its products_count does.
            ->when(isset($filters['category_id']), fn ($query) => $query->whereIn('category_id', Category::query()
                ->select('id')
                ->where('id', $filters['category_id'])
                ->orWhere('parent_id', $filters['category_id'])))
            ->when(isset($filters['brand_id']), fn ($query) => $query->where('brand_id', $filters['brand_id']))
            ->when(isset($filters['is_available']), fn ($query) => $query->where('is_available', $filters['is_available']))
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
            });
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

            // Only a product with nothing available can be coming soon (recompute keeps it so).
            if ($product->is_available) {
                $product->coming_soon = false;
            }

            $product->save();
            $this->audit->logChanges(AuditType::Product, 'product.updated', $product, null, self::DERIVED);
            $this->revalidateMoved($product);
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
            $changed = $product->wasChanged('is_visible');
            $this->audit->logChanges(AuditType::Product, 'product.visibility_changed', $product, ['is_visible']);
            $this->display->recompute($product);

            if ($changed) {
                $this->revalidate->product($product, visibilityChanged: true);
            }
        });

        return $product;
    }

    /**
     * Shows or hides several products, each as setVisibility() (audited one by one), in one
     * transaction.
     *
     * @param  list<int>  $ids
     * @return int How many products changed
     */
    public function bulkSetVisibility(array $ids, bool $visible): int
    {
        return DB::transaction(function () use ($ids, $visible): int {
            $changed = 0;

            foreach (Product::query()->whereKey($ids)->orderBy('id')->get() as $product) {
                $before = $product->is_visible;
                $this->setVisibility($product, $visible);
                $changed += (int) ($before !== $product->is_visible);
            }

            return $changed;
        });
    }

    /**
     * Moves several products to one leaf category, each audited as product.updated, in one
     * transaction. The wholesale price follows the new category's percentage (recompute).
     *
     * @param  list<int>  $ids
     * @return int How many products changed
     */
    public function bulkMoveToCategory(array $ids, int $categoryId): int
    {
        $this->assertLeafCategory($categoryId);

        return DB::transaction(function () use ($ids, $categoryId): int {
            $changed = 0;

            foreach (Product::query()->whereKey($ids)->orderBy('id')->get() as $product) {
                $product->category_id = $categoryId;
                $product->save();

                if (! $product->wasChanged('category_id')) {
                    continue;
                }

                $changed++;
                $this->audit->logChanges(AuditType::Product, 'product.updated', $product, ['category_id']);
                $this->revalidateMoved($product);
                $this->display->recompute($product);
            }

            return $changed;
        });
    }

    /**
     * Deletes several products as delete() does, each in its own transaction (its image files go
     * after it commits). A product in an order is kept and listed in in_use.
     *
     * @param  list<int>  $ids
     * @return array{deleted: list<int>, in_use: list<int>}
     */
    public function bulkDelete(array $ids): array
    {
        $result = ['deleted' => [], 'in_use' => []];

        foreach (Product::query()->whereKey($ids)->orderBy('id')->get() as $product) {
            if ($product->orderItems()->exists()) {
                $result['in_use'][] = $product->id;

                continue;
            }

            $this->delete($product);
            $result['deleted'][] = $product->id;
        }

        return $result;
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
            $this->revalidate->product($product, visibilityChanged: true);
        });

        foreach ($images as $image) {
            $this->imageFiles->delete($image->path_base);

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
                    $this->imageFiles->copy($image->path_base, $pathBase);
                    $copiedFiles[] = $pathBase;

                    $newImage = $image->replicate();
                    $newImage->product_id = $copy->id;
                    $newImage->path_base = $pathBase;
                    $newImage->save();
                    $newImage->values()->attach($image->valueIds());
                }

                $this->display->recompute($copy);

                return $copy;
            });
        } catch (\Throwable $exception) {
            $this->imageFiles->delete(...$copiedFiles);

            throw $exception;
        }

        return $copy;
    }

    /**
     * A product moved to another category or brand, or put on or off the home page, also leaves
     * the old pages (the new ones come from recompute).
     */
    private function revalidateMoved(Product $product): void
    {
        $previous = $product->getPrevious();

        // A visible product that moves can empty its old category or fill the new one, and the
        // category tree on every page (home) leaves out the empty ones.
        if ($product->wasChanged('category_id')) {
            $this->revalidate->add(...$this->revalidate->categoryTags($previous['category_id'] ?? null), ...($product->is_visible ? ['home'] : []));
        }

        if ($product->wasChanged('brand_id') && ($previous['brand_id'] ?? null) !== null) {
            $this->revalidate->add("brand:{$previous['brand_id']}");
        }

        if ($product->wasChanged(['is_featured', 'featured_sort', 'is_offer']) || ($product->wasChanged('coming_soon') && $product->is_visible)) {
            $this->revalidate->add('home');
        }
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
}
