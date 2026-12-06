<?php

namespace App\Http\Resources\Concerns;

use App\Support\PerPage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Returns {data, meta:{page, per_page, total}}.
 *
 * Usage in a controller:
 *   return $this->paginated(Product::query()->where(...), ProductResource::class);              // store
 *   return $this->paginated(Order::query(), OrderResource::class, PerPage::ADMIN_MAX, PerPage::ADMIN_DEFAULT); // admin
 */
trait PaginatesResponse
{
    /**
     * @param  Builder|LengthAwarePaginator  $query  a query (paginated here from ?page & ?per_page) or a ready paginator
     * @param  class-string<JsonResource>  $resource
     */
    protected function paginated(Builder|Relation|LengthAwarePaginator $query, string $resource, int $max = PerPage::STORE_MAX, int $default = PerPage::STORE_DEFAULT): JsonResponse
    {
        $paginator = $query instanceof LengthAwarePaginator
            ? $query
            : $query->paginate(PerPage::resolve(request(), $max, $default));

        return response()->json([
            'data' => $resource::collection($paginator->getCollection())->resolve(request()),
            'meta' => [
                'page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }
}
