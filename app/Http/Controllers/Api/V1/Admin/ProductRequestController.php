<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\ProductRequestStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ProductRequests\ProductRequestIndexRequest;
use App\Http\Requests\Admin\ProductRequests\ProductRequestStatusRequest;
use App\Http\Resources\Admin\AdminProductRequestResource;
use App\Http\Resources\Concerns\PaginatesResponse;
use App\Models\ProductRequest;
use App\Services\ProductRequestService;
use App\Support\PerPage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/**
 * Products customers asked for (REQ20).
 */
class ProductRequestController extends Controller
{
    use PaginatesResponse;

    public function __construct(private readonly ProductRequestService $productRequests) {}

    public function index(ProductRequestIndexRequest $request): JsonResponse
    {
        $q = $request->validated('q');
        $query = $this->productRequests->listQuery($request->enum('status', ProductRequestStatus::class), $q);

        return $this->paginated($query, AdminProductRequestResource::class, PerPage::ADMIN_MAX, PerPage::ADMIN_DEFAULT, [
            'status_counts' => $this->productRequests->statusCounts($q),
        ]);
    }

    public function update(ProductRequestStatusRequest $request, ProductRequest $productRequest): AdminProductRequestResource
    {
        return AdminProductRequestResource::make($this->productRequests->updateStatus($productRequest, $request->enum('status', ProductRequestStatus::class)));
    }

    public function destroy(ProductRequest $productRequest): Response
    {
        $this->productRequests->delete($productRequest);

        return response()->noContent();
    }
}
