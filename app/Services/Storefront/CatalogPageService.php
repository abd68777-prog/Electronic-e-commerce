<?php

namespace App\Services\Storefront;

use App\Enums\BannerLinkType;
use App\Exceptions\ApiException;
use App\Models\Banner;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\Testimonial;
use App\Services\TestimonialService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\DB;

/**
 * The public catalog pages: home, category tree, category and brand pages, and the product page.
 * Hidden categories, brands and products are never served.
 *
 * Not cached here: the storefront caches these pages with tags and refreshes them on
 * revalidation (RevalidateBuffer, T29).
 */
class CatalogPageService
{
    public const HOME_PRODUCTS = 12;

    public const SIMILAR_PRODUCTS = 8;

    /** Products in each category section of the home page. */
    public const SECTION_PRODUCTS = 6;

    /** With fewer best sellers than this the home page shows none. */
    public const MIN_BEST_SELLERS = 4;

    public function __construct(private readonly ProductListingService $listing, private readonly BestSellers $bestSellers, private readonly TestimonialService $testimonials) {}

    /**
     * @return array{
     *     banners: list<array{banner: Banner, link: array{type: string, slug?: string, url?: string}}>,
     *     categories: Collection<int, Category>,
     *     brands: Collection<int, Brand>,
     *     featured: Collection<int, Product>,
     *     latest: Collection<int, Product>,
     *     offers: Collection<int, Product>,
     *     best_sellers: Collection<int, Product>,
     *     category_sections: list<array{category: Category, products: Collection<int, Product>}>,
     *     testimonials: Collection<int, Testimonial>
     * }
     */
    public function home(): array
    {
        $categories = $this->mainCategoriesWithStock()->orderBy('sort')->orderBy('id')->get();
        $lists = array_map(fn (Builder $products) => $this->listing->withCardRelations($products)->get(), $this->homeLists());

        if ($lists['best_sellers']->count() < self::MIN_BEST_SELLERS) {
            $lists['best_sellers'] = new Collection;
        }

        return [
            'banners' => $this->banners(),
            'categories' => $categories,
            'brands' => Brand::query()->where('is_visible', true)->orderBy('sort')->orderBy('id')->get(),
            ...$lists,
            'category_sections' => $this->categorySections($categories),
            'testimonials' => $this->testimonials->forHome(),
        ];
    }

    /**
     * The ids of the products the home page shows, on its lists or on a review, for revalidation.
     *
     * @return list<int>
     */
    public function homeProductIds(): array
    {
        $listed = array_map(fn (Builder $products) => $products->pluck('products.id')->all(), $this->homeLists());

        if (count($listed['best_sellers']) < self::MIN_BEST_SELLERS) {
            $listed['best_sellers'] = [];
        }

        return array_values(array_unique(array_map('intval', array_merge($this->sectionProductIds()->flatten()->all(), $this->testimonials->homeProductIds(), ...array_values($listed)))));
    }

    /**
     * The products of each home page list, without what their cards load.
     *
     * @return array<string, Builder<Product>>
     */
    private function homeLists(): array
    {
        $available = fn (): Builder => Product::query()->visibleInStore()->where('products.is_available', true)->limit(self::HOME_PRODUCTS);

        return [
            'featured' => $available()->where('products.is_featured', true)->orderBy('products.featured_sort')->orderByDesc('products.id'),
            'latest' => $available()->orderByDesc('products.published_at')->orderByDesc('products.id'),
            'offers' => $available()->where('products.is_offer', true)->orderByDesc('products.id'),
            'best_sellers' => $available()->tap(function (Builder $products): void {
                $this->bestSellers->filter($products);
                $this->bestSellers->order($products);
            }),
        ];
    }

    /**
     * One section per main category, in their order, with the newest products of the category and its
     * visible children (REQ20). A category without one is left out.
     *
     * @param  Collection<int, Category>  $categories
     * @return list<array{category: Category, products: Collection<int, Product>}>
     */
    private function categorySections(Collection $categories): array
    {
        $idsByCategory = $this->sectionProductIds();
        $products = $this->listing->withCardRelations(Product::query()->whereKey($idsByCategory->flatten()->all()))->get()->keyBy('id');

        return $categories
            ->filter(fn (Category $category) => $idsByCategory->has($category->id))
            ->map(fn (Category $category) => [
                'category' => $category,
                'products' => new Collection($idsByCategory[$category->id]->map(fn (int $id) => $products->get($id))->filter()->values()),
            ])
            ->values()
            ->all();
    }

    /**
     * The newest available products of every main category (its own and its children's), ranked in
     * one query for all of them.
     *
     * @return SupportCollection<int, SupportCollection<int, int>> Product ids per main category id
     */
    private function sectionProductIds(): SupportCollection
    {
        $mainCategory = 'COALESCE(section_categories.parent_id, section_categories.id)';
        $ranked = Product::query()
            ->visibleInStore()
            ->where('products.is_available', true)
            ->join('categories as section_categories', 'section_categories.id', '=', 'products.category_id')
            ->selectRaw("products.id, {$mainCategory} as main_category_id")
            ->selectRaw("ROW_NUMBER() OVER (PARTITION BY {$mainCategory} ORDER BY products.published_at DESC, products.id DESC) as place");

        return DB::query()
            ->fromSub($ranked, 'ranked')
            ->where('place', '<=', self::SECTION_PRODUCTS)
            ->orderBy('main_category_id')
            ->orderBy('place')
            ->get(['id', 'main_category_id'])
            ->groupBy('main_category_id')
            ->map(fn (SupportCollection $rows) => $rows->map(fn (object $row) => (int) $row->id)->values());
    }

    /**
     * Visible main categories with their visible children, in order, leaving out every category
     * with nothing to buy (REQ14): a child shows when one of its products is visible, publishable and
     * available; a main category when one of its own products is, or one of its children shows.
     * A category comes back by itself when stock returns.
     *
     * @return Collection<int, Category>
     */
    public function categoryTree(): Collection
    {
        return $this->mainCategoriesWithStock()
            ->with(['children' => fn (HasMany $children) => $this->withStock($children->getQuery()->where('is_visible', true))->orderBy('sort')->orderBy('id')])
            ->orderBy('sort')
            ->orderBy('id')
            ->get();
    }

    /**
     * @return Builder<Category>
     */
    private function mainCategoriesWithStock(): Builder
    {
        return Category::query()
            ->whereNull('parent_id')
            ->where('is_visible', true)
            ->where(fn (Builder $main) => $this->withStock($main)
                ->orWhereHas('children', fn (Builder $child) => $this->withStock($child->where('is_visible', true))));
    }

    /**
     * Categories with a product the store sells now. The category's own visibility is the caller's.
     *
     * @param  Builder<Category>  $categories
     * @return Builder<Category>
     */
    private function withStock(Builder $categories): Builder
    {
        // The model's own table name: a subcategory inside whereHas('children') is an alias.
        $categoryId = $categories->getModel()->qualifyColumn('id');

        return $categories->whereExists(fn ($products) => $products->selectRaw('1')
            ->from('products')
            ->whereColumn('products.category_id', $categoryId)
            ->where('products.is_visible', true)
            ->where('products.is_publishable', true)
            ->where('products.is_available', true));
    }

    /**
     * A visible category whose parent (if any) is visible too, with its parent and visible children.
     */
    public function category(string $slug): Category
    {
        $category = Category::query()
            ->with(['parent', 'children' => fn ($children) => $children->where('is_visible', true)->orderBy('sort')->orderBy('id')])
            ->where('slug', $slug)
            ->where('is_visible', true)
            ->first();

        if ($category === null || ($category->parent !== null && ! $category->parent->is_visible)) {
            throw ApiException::make('NOT_FOUND', 404);
        }

        return $category;
    }

    public function brand(string $slug): Brand
    {
        return Brand::query()->where('slug', $slug)->where('is_visible', true)->first()
            ?? throw ApiException::make('NOT_FOUND', 404);
    }

    /**
     * The product page. A slug that never existed is NOT_FOUND; a product the store hides is
     * PRODUCT_UNAVAILABLE with its category, so the store can link to it instead.
     */
    public function product(string $slug): Product
    {
        $product = Product::query()->with('category')->where('slug', $slug)->first()
            ?? throw ApiException::make('NOT_FOUND', 404);

        if (! Product::query()->visibleInStore()->whereKey($product->id)->exists()) {
            throw ApiException::make('PRODUCT_UNAVAILABLE', 404, [
                'category' => ['slug' => $product->category->slug, 'name' => $product->category->localized('name')],
            ]);
        }

        return $product->load([
            'brand',
            'category.parent',
            'optionTypes',
            'images' => fn ($images) => $images->processed(),
            'activeVariants' => fn ($variants) => $variants->whereNotNull('retail_price')->orderBy('sort')->orderBy('id')->with('values'),
        ]);
    }

    /**
     * Up to 8 available products of the same subcategory, newest first, without the product itself.
     *
     * @return Collection<int, Product>
     */
    public function similar(Product $product): Collection
    {
        return $this->availableProducts()
            ->where('products.category_id', $product->category_id)
            ->whereKeyNot($product->id)
            ->orderByDesc('products.published_at')
            ->orderByDesc('products.id')
            ->limit(self::SIMILAR_PRODUCTS)
            ->get();
    }

    /**
     * @return Builder<Product>
     */
    private function availableProducts(): Builder
    {
        return $this->listing->withCardRelations(Product::query()->visibleInStore()->where('products.is_available', true));
    }

    /**
     * Active banners inside their dates, in order. A link to a product, category or brand the store does not show
     * (or that no longer exists) becomes type none.
     *
     * @return list<array{banner: Banner, link: array{type: string, slug?: string, url?: string}}>
     */
    private function banners(): array
    {
        $banners = Banner::query()->showing()->orderBy('sort')->orderBy('id')->get();
        $targets = fn (BannerLinkType $type) => $banners->where('link_type', $type)->pluck('link_target')->filter()->map(fn ($id) => (int) $id)->all();

        $slugs = [
            BannerLinkType::Product->value => Product::query()->visibleInStore()->whereKey($targets(BannerLinkType::Product))->pluck('slug', 'id'),
            BannerLinkType::Category->value => Category::query()
                ->whereKey($targets(BannerLinkType::Category))
                ->where('is_visible', true)
                ->where(fn ($level) => $level->whereNull('parent_id')->orWhereHas('parent', fn ($parent) => $parent->where('is_visible', true)))
                ->pluck('slug', 'id'),
            BannerLinkType::Brand->value => Brand::query()->whereKey($targets(BannerLinkType::Brand))->where('is_visible', true)->pluck('slug', 'id'),
        ];

        return $banners->map(function (Banner $banner) use ($slugs): array {
            $type = $banner->link_type;
            $link = ['type' => BannerLinkType::None->value];

            if ($type === BannerLinkType::Url && filled($banner->link_target)) {
                $link = ['type' => $type->value, 'url' => $banner->link_target];
            } elseif (isset($slugs[$type->value]) && ($slug = $slugs[$type->value]->get((int) $banner->link_target)) !== null) {
                $link = ['type' => $type->value, 'slug' => $slug];
            }

            return ['banner' => $banner, 'link' => $link];
        })->all();
    }
}
