<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\TraderStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Customers\ReasonRequest;
use App\Http\Requests\Admin\Customers\TraderIndexRequest;
use App\Http\Resources\Admin\AdminTraderListItemResource;
use App\Http\Resources\Admin\AdminTraderResource;
use App\Http\Resources\Concerns\PaginatesResponse;
use App\Models\TraderProfile;
use App\Services\CustomerService;
use App\Services\TraderStatusService;
use App\Support\PerPage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Trader accounts in the panel. {id} is the user's id; a user without a trader profile is not found.
 */
class TraderController extends Controller
{
    use PaginatesResponse;

    public function __construct(
        private readonly CustomerService $customers,
        private readonly TraderStatusService $traders,
    ) {}

    public function index(TraderIndexRequest $request): JsonResponse
    {
        $q = $request->validated('q');
        $query = $this->customers->tradersQuery(TraderStatus::from($request->validated('status')), $q, $request->validated('sort'));

        return $this->paginated($query, AdminTraderListItemResource::class, PerPage::ADMIN_MAX, PerPage::ADMIN_DEFAULT, [
            'status_counts' => $this->customers->traderStatusCounts($q),
        ]);
    }

    public function show(int $id): AdminTraderResource
    {
        return AdminTraderResource::make($this->profile($id));
    }

    public function approve(Request $request, int $id): AdminTraderResource
    {
        return AdminTraderResource::make($this->traders->approve($this->profile($id), $request->user()));
    }

    public function reject(ReasonRequest $request, int $id): AdminTraderResource
    {
        return AdminTraderResource::make($this->traders->reject($this->profile($id), $request->user(), $request->validated('reason')));
    }

    public function suspend(ReasonRequest $request, int $id): AdminTraderResource
    {
        return AdminTraderResource::make($this->traders->suspend($this->profile($id), $request->user(), $request->validated('reason')));
    }

    public function reactivate(Request $request, int $id): AdminTraderResource
    {
        return AdminTraderResource::make($this->traders->reactivate($this->profile($id), $request->user()));
    }

    private function profile(int $id): TraderProfile
    {
        return $this->customers->findTraderProfile($id);
    }
}
