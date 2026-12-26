<?php

namespace App\Http\Controllers\Api\V1\Store;

use App\Http\Controllers\Controller;
use App\Http\Requests\Store\Catalog\ProductListRequest;
use App\Http\Resources\Concerns\PaginatesResponse;
use App\Http\Resources\Store\BrandPageResource;
use App\Http\Resources\Store\CategoryNodeResource;
use App\Http\Resources\Store\CategoryPageResource;
use App\Http\Resources\Store\FacetsResource;
use App\Http\Resources\Store\HomeResource;
use App\Http\Resources\Store\ProductCardResource;
use App\Http\Resources\Store\ProductDetailResource;
use App\Models\Product;
use App\Services\Storefront\CatalogPageService;
use App\Services\Storefront\ProductListingService;
use App\Support\PerPage;
use App\Support\StoreViewer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * The public catalog: home, categories, brands, product listings with facets, and product pages.
 */
class CatalogController extends Controller
{
    use PaginatesResponse;

    public function __construct(
        private readonly CatalogPageService $pages,
        private readonly ProductListingService $listing,
    ) {}

    public function home(): HomeResource
    {
        return HomeResource::make($this->pages->home());
    }

    public function categories(): AnonymousResourceCollection
    {
        return CategoryNodeResource::collection($this->pages->categoryTree());
    }

    public function category(string $slug): CategoryPageResource
    {
        return CategoryPageResource::make($this->pages->category($slug));
    }

    public function allProducts(ProductListRequest $request): JsonResponse
    {
        return $this->products($request, Product::query()->visibleInStore());
    }

    public function allFacets(ProductListRequest $request): FacetsResource
    {
        return $this->facets($request, Product::query()->visibleInStore());
    }

    public function categoryProducts(ProductListRequest $request, string $slug): JsonResponse
    {
        return $this->products($request, $this->listing->forCategory($this->pages->category($slug)));
    }

    public function categoryFacets(ProductListRequest $request, string $slug): FacetsResource
    {
        return $this->facets($request, $this->listing->forCategory($this->pages->category($slug)));
    }

    public function brand(string $slug): BrandPageResource
    {
        return BrandPageResource::make($this->pages->brand($slug));
    }

    public function brandProducts(ProductListRequest $request, string $slug): JsonResponse
    {
        return $this->products($request, $this->listing->forBrand($this->pages->brand($slug), $request->validated('category')));
    }

    public function brandFacets(ProductListRequest $request, string $slug): FacetsResource
    {
        $brand = $this->pages->brand($slug);
        $filters = $request->filters();
        $trader = StoreViewer::isApprovedTrader($request);
        $scope = $this->listing->forBrand($brand, $request->validated('category'));

        return FacetsResource::make([
            ...$this->listing->facets($scope, $filters, $trader),
            'categories' => $this->listing->categoryFacet($brand, $filters, $trader),
        ]);
    }

    public function product(string $slug): ProductDetailResource
    {
        $product = $this->pages->product($slug);
        $product->setRelation('similar', $this->pages->similar($product));

        return ProductDetailResource::make($product);
    }

    private function products(ProductListRequest $request, Builder $scope): JsonResponse
    {
        $paginator = $this->listing->paginate($scope, $request->filters(), StoreViewer::isApprovedTrader($request), PerPage::store($request));

        return $this->paginated($paginator, ProductCardResource::class);
    }

    private function facets(ProductListRequest $request, Builder $scope): FacetsResource
    {
        return FacetsResource::make($this->listing->facets($scope, $request->filters(), StoreViewer::isApprovedTrader($request)));
    }
}
