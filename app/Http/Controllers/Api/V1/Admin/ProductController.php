<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Catalog\ProductIndexRequest;
use App\Http\Requests\Admin\Catalog\ProductRequest;
use App\Http\Requests\Admin\Catalog\ProductVisibilityRequest;
use App\Http\Resources\Admin\AdminProductListItemResource;
use App\Http\Resources\Admin\AdminProductResource;
use App\Http\Resources\Concerns\PaginatesResponse;
use App\Models\Product;
use App\Services\Catalog\ProductService;
use App\Support\PerPage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

class ProductController extends Controller
{
    use PaginatesResponse;

    public function __construct(private readonly ProductService $products) {}

    public function index(ProductIndexRequest $request): JsonResponse
    {
        return $this->paginated($this->products->listQuery($request->filters()), AdminProductListItemResource::class, PerPage::ADMIN_MAX, PerPage::ADMIN_DEFAULT);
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

    private function present(Product $product): AdminProductResource
    {
        $product->refresh()->load([
            'category', 'brand', 'optionTypes', 'images',
            'variants' => fn ($query) => $query->orderBy('sort')->orderBy('id'),
            'variants.values.optionType',
        ]);
        $product->variants->each->setRelation('product', $product);

        return AdminProductResource::make($product);
    }
}
