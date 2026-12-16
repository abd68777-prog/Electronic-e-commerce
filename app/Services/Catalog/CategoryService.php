<?php

namespace App\Services\Catalog;

use App\Enums\AuditType;
use App\Exceptions\ApiException;
use App\Jobs\RecomputeCategoryProducts;
use App\Models\Category;
use App\Services\AuditLogger;
use App\Services\Storefront\RevalidateBuffer;
use App\Support\Slug;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Admin categories: two levels only. A product sits on the lowest level, so a main category
 * either holds products or has subcategories, never both.
 */
class CategoryService
{
    private const WHOLESALE_FIELDS = ['wholesale_discount_pct', 'wholesale_min_qty'];

    public function __construct(private readonly SortService $sorter, private readonly AuditLogger $audit, private readonly RevalidateBuffer $revalidate) {}

    /**
     * Main categories in order, each with its ordered subcategories and product counts
     * (a main category counts its subcategories' products too).
     *
     * @return Collection<int, Category>
     */
    public function tree(): Collection
    {
        return Category::query()
            ->whereNull('parent_id')
            ->withCount($this->counts())
            ->with(['children' => fn ($query) => $query->withCount($this->counts())->orderBy('sort')->orderBy('id')])
            ->orderBy('sort')
            ->orderBy('id')
            ->get()
            ->each(fn (Category $category) => $this->addChildrenCount($category));
    }

    /**
     * Loads the counts (and subcategories of a main category) for the admin resource.
     */
    public function present(Category $category): Category
    {
        $category->loadCount($this->counts());

        if ($category->parent_id === null) {
            $category->load(['children' => fn ($query) => $query->withCount($this->counts())->orderBy('sort')->orderBy('id')]);
            $this->addChildrenCount($category);
        }

        return $category;
    }

    /**
     * @param  array<string, mixed>  $data  Validated AdminCategoryInput
     */
    public function create(array $data): Category
    {
        $this->assertParentAllowed(null, $data['parent_id'] ?? null);

        $category = new Category($data);
        $category->slug = $data['slug'] ?? Slug::unique('categories', [$data['name_en'] ?? null, $data['name_ar']], 'category');
        $category->sort = (int) Category::query()->where('parent_id', $category->parent_id)->max('sort') + 1;

        DB::transaction(function () use ($category): void {
            $category->save();
            $this->audit->logCreated(AuditType::Catalog, 'category.created', $category);
            $this->revalidate->add('home', ...$this->revalidate->categoryTags($category->id));
        });

        return $this->present($category);
    }

    /**
     * @param  array<string, mixed>  $data  Validated AdminCategoryInput (any subset)
     */
    public function update(Category $category, array $data): Category
    {
        if (array_key_exists('parent_id', $data) && $data['parent_id'] !== $category->parent_id) {
            $this->assertParentAllowed($category, $data['parent_id']);
        }

        DB::transaction(function () use ($category, $data): void {
            $category->fill($data);

            if (array_key_exists('slug', $data) && $data['slug'] === null) {
                $category->slug = Slug::unique('categories', [$category->name_en, $category->name_ar], 'category', $category->id);
            }

            $category->save();

            // The wholesale fields are prices (type=price); the rest is the catalog.
            $this->audit->logChanges(AuditType::Price, 'price.category_updated', $category, self::WHOLESALE_FIELDS);
            $this->audit->logChanges(AuditType::Catalog, 'category.updated', $category, null, self::WHOLESALE_FIELDS);

            $previousParent = $category->getPrevious()['parent_id'] ?? null;
            $this->revalidate->add('home', ...$this->revalidate->categoryTags($category->id), ...($category->wasChanged('parent_id') && $previousParent !== null ? ["category:{$previousParent}"] : []));

            // The wholesale fields change prices; the names are part of the products' search text.
            if ($category->wasChanged([...self::WHOLESALE_FIELDS, 'name_ar', 'name_en'])) {
                RecomputeCategoryProducts::dispatch($category->id, $category->wasChanged(self::WHOLESALE_FIELDS))->afterCommit();
            }
        });

        return $this->present($category);
    }

    /**
     * Only an empty category (no products, no subcategories, no coupon scoped to it) can be deleted;
     * hide it instead. 409 IN_USE says what still uses it in details.
     */
    public function delete(Category $category): void
    {
        $counts = [
            'products_count' => $category->products()->count(),
            'children_count' => $category->children()->count(),
            'coupons_count' => $category->coupons()->count(),
        ];

        if (array_sum($counts) > 0) {
            throw ApiException::make('IN_USE', 409, $counts);
        }

        DB::transaction(function () use ($category): void {
            $this->revalidate->add('home', ...$this->revalidate->categoryTags($category->id));
            $category->delete();
            $this->audit->logDeleted(AuditType::Catalog, 'category.deleted', $category);
        });
    }

    /**
     * Orders the categories of one level: the main categories, or the subcategories of one parent.
     *
     * @param  list<int>  $ids
     */
    public function sort(array $ids): void
    {
        $parentId = Category::query()->whereKey($ids[0] ?? 0)->value('parent_id');

        $this->sorter->apply(Category::query()->where('parent_id', $parentId), $ids, AuditType::Catalog, $parentId);
        $this->revalidate->add('home', ...($parentId === null ? [] : ["category:{$parentId}"]));
    }

    private function assertParentAllowed(?Category $category, ?int $parentId): void
    {
        if ($parentId === null) {
            return;
        }

        $parent = Category::query()->findOrFail($parentId);

        $error = match (true) {
            $category !== null && $parent->id === $category->id,
            $parent->parent_id !== null => 'catalog.max_depth',
            $category !== null && $category->children()->exists() => 'catalog.parent_has_children',
            $parent->products()->exists() => 'catalog.parent_has_products',
            default => null,
        };

        if ($error !== null) {
            throw ValidationException::withMessages(['parent_id' => __($error)]);
        }
    }

    /**
     * wholesale_from_pct_count: products with an active variant priced at wholesale by the category's
     * percentage (no manual wholesale price, product not excluded).
     *
     * @return array<int|string, mixed>
     */
    private function counts(): array
    {
        return [
            'products',
            'products as wholesale_from_pct_count' => fn ($products) => $products
                ->where('wholesale_excluded', false)
                ->whereHas('activeVariants', fn ($variants) => $variants->whereNull('wholesale_price')->whereNotNull('retail_price')),
        ];
    }

    /**
     * A subcategory with its own percentage does not follow its parent's, so it is not added to the
     * parent's wholesale_from_pct_count.
     */
    private function addChildrenCount(Category $category): void
    {
        $category->products_count = (int) $category->products_count + (int) $category->children->sum('products_count');
        $category->wholesale_from_pct_count = (int) $category->wholesale_from_pct_count
            + (int) $category->children->whereNull('wholesale_discount_pct')->sum('wholesale_from_pct_count');
    }
}
