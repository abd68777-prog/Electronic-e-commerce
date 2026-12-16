<?php

namespace App\Services\Storefront;

use App\Enums\BannerLinkType;
use App\Exceptions\ApiException;
use App\Models\Banner;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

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

    public function __construct(private readonly ProductListingService $listing) {}

    /**
     * @return array{
     *     banners: list<array{banner: Banner, link: array{type: string, slug?: string, url?: string}}>,
     *     categories: Collection<int, Category>,
     *     brands: Collection<int, Brand>,
     *     featured: Collection<int, Product>,
     *     latest: Collection<int, Product>
     * }
     */
    public function home(): array
    {
        return [
            'banners' => $this->banners(),
            'categories' => Category::query()->whereNull('parent_id')->where('is_visible', true)->orderBy('sort')->orderBy('id')->get(),
            'brands' => Brand::query()->where('is_visible', true)->orderBy('sort')->orderBy('id')->get(),
            'featured' => $this->availableProducts()
                ->where('products.is_featured', true)
                ->orderBy('products.featured_sort')
                ->orderByDesc('products.id')
                ->limit(self::HOME_PRODUCTS)
                ->get(),
            'latest' => $this->availableProducts()
                ->orderByDesc('products.published_at')
                ->orderByDesc('products.id')
                ->limit(self::HOME_PRODUCTS)
                ->get(),
        ];
    }

    /**
     * The ids of the products the home page shows (featured and latest), for revalidation.
     *
     * @return list<int>
     */
    public function homeProductIds(): array
    {
        $available = fn () => Product::query()->visibleInStore()->where('products.is_available', true)->limit(self::HOME_PRODUCTS);

        return array_values(array_unique(array_map('intval', [
            ...$available()->where('products.is_featured', true)->orderBy('products.featured_sort')->orderByDesc('products.id')->pluck('products.id')->all(),
            ...$available()->orderByDesc('products.published_at')->orderByDesc('products.id')->pluck('products.id')->all(),
        ])));
    }

    /**
     * Visible main categories with their visible children, in order.
     *
     * @return Collection<int, Category>
     */
    public function categoryTree(): Collection
    {
        return Category::query()
            ->whereNull('parent_id')
            ->where('is_visible', true)
            ->with(['children' => fn ($children) => $children->where('is_visible', true)->orderBy('sort')->orderBy('id')])
            ->orderBy('sort')
            ->orderBy('id')
            ->get();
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
