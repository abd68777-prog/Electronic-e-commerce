<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\VariantStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Catalog\ProductBulkCategoryRequest;
use App\Http\Requests\Admin\Catalog\ProductBulkDeleteRequest;
use App\Http\Requests\Admin\Catalog\ProductBulkVisibilityRequest;
use App\Http\Requests\Admin\Catalog\ProductIndexRequest;
use App\Http\Requests\Admin\Catalog\ProductOptionsRequest;
use App\Http\Requests\Admin\Catalog\ProductRequest;
use App\Http\Requests\Admin\Catalog\ProductVisibilityRequest;
use App\Http\Requests\Admin\Catalog\VariantsUpdateRequest;
use App\Http\Resources\Admin\AdminProductListItemResource;
use App\Http\Resources\Admin\AdminProductResource;
use App\Http\Resources\Concerns\PaginatesResponse;
use App\Models\Product;
use App\Services\Catalog\ProductService;
use App\Services\Catalog\VariantService;
use App\Support\PerPage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

class ProductController extends Controller
{
    use PaginatesResponse;

    public function __construct(private readonly ProductService $products) {}

    public function index(ProductIndexRequest $request): JsonResponse
    {
        $filters = $request->filters();

        return $this->paginated(
            $this->products->listQuery($filters),
            AdminProductListItemResource::class,
            PerPage::ADMIN_MAX,
            PerPage::ADMIN_DEFAULT,
            ['counts' => $this->products->tabCounts($filters)],
        );
    }

    public function store(ProductRequest $request): JsonResponse
    {
        return $this->present($this->products->create($request->validated()))->response()->setStatusCode(201);
    }

    public function show(Product $product): AdminProductResource
    {
        return $this->present($product);
    }

    public function update(ProductRequest $request, Product $product): AdminProductResource
    {
        return $this->present($this->products->update($product, $request->validated()));
    }

    public function bulkVisibility(ProductBulkVisibilityRequest $request): JsonResponse
    {
        return response()->json(['data' => [
            'changed' => $this->products->bulkSetVisibility($request->validated('ids'), $request->boolean('is_visible')),
        ]]);
    }

    public function bulkCategory(ProductBulkCategoryRequest $request): JsonResponse
    {
        return response()->json(['data' => [
            'changed' => $this->products->bulkMoveToCategory($request->validated('ids'), (int) $request->validated('category_id')),
        ]]);
    }

    public function bulkDestroy(ProductBulkDeleteRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->products->bulkDelete($request->validated('ids'))]);
    }

    public function destroy(Product $product): Response
    {
        $this->products->delete($product);

        return response()->noContent();
    }

    public function duplicate(Product $product): JsonResponse
    {
        return $this->present($this->products->duplicate($product))->response()->setStatusCode(201);
    }

    public function visibility(ProductVisibilityRequest $request, Product $product): AdminProductResource
    {
        return $this->present($this->products->setVisibility($product, $request->boolean('is_visible')));
    }

    public function options(ProductOptionsRequest $request, Product $product, VariantService $variants): AdminProductResource
    {
        return $this->present($variants->setOptions($product, $request->validated('option_types'), $request->boolean('confirm')));
    }

    public function variants(VariantsUpdateRequest $request, Product $product, VariantService $variants): AdminProductResource
    {
        return $this->present($variants->updateVariants($product, $request->validated('variants')));
    }

    private function present(Product $product): AdminProductResource
    {
        $product->refresh()->load([
            'category', 'brand', 'optionTypes', 'images',
            // Active variants first, then archived ones, each by sort.
            'variants' => fn ($query) => $query->orderByRaw('status = ? desc', [VariantStatus::Active->value])->orderBy('sort')->orderBy('id'),
            'variants.values',
        ]);
        $product->variants->each->setRelation('product', $product);

        return AdminProductResource::make($product);
    }
}
