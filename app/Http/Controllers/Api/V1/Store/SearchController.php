<?php

namespace App\Http\Controllers\Api\V1\Store;

use App\Http\Controllers\Controller;
use App\Http\Requests\Store\Catalog\SearchRequest;
use App\Http\Requests\Store\Catalog\SuggestRequest;
use App\Http\Resources\Concerns\PaginatesResponse;
use App\Http\Resources\Store\FacetsResource;
use App\Http\Resources\Store\ProductCardResource;
use App\Services\Storefront\ProductListingService;
use App\Services\Storefront\SearchService;
use App\Support\PerPage;
use App\Support\StoreViewer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Store search: results with the listing filters, their facets, and instant suggestions.
 */
class SearchController extends Controller
{
    use PaginatesResponse;

    public function __construct(
        private readonly SearchService $search,
        private readonly ProductListingService $listing,
    ) {}

    public function index(SearchRequest $request): JsonResponse
    {
        [$scope, $relevance] = $this->search->scope($request->searchQuery());

        $paginator = $this->listing->paginate($scope, $request->filters(), StoreViewer::isApprovedTrader($request), PerPage::store($request), $relevance);

        return $this->paginated($paginator, ProductCardResource::class);
    }

    public function facets(SearchRequest $request): FacetsResource
    {
        [$scope] = $this->search->scope($request->searchQuery());

        return FacetsResource::make($this->listing->facets($scope, $request->filters(), StoreViewer::isApprovedTrader($request)));
    }

    /**
     * GET /barcode/{code}: where a scanned barcode leads, {product_slug, variant_id}.
     */
    public function barcode(string $code): JsonResponse
    {
        return response()->json(['data' => $this->search->findByBarcode($code)]);
    }

    public function suggest(SuggestRequest $request): AnonymousResourceCollection
    {
        return ProductCardResource::collection(
            $this->search->suggest($request->validated('q'), StoreViewer::isApprovedTrader($request)),
        );
    }
}
