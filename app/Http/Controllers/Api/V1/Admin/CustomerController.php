<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Customers\CustomerEmailRequest;
use App\Http\Requests\Admin\Customers\CustomerIndexRequest;
use App\Http\Requests\Admin\Customers\ReasonRequest;
use App\Http\Requests\Admin\Customers\ShopRequest;
use App\Http\Resources\Admin\AdminCustomerListItemResource;
use App\Http\Resources\Admin\AdminCustomerResource;
use App\Http\Resources\Admin\AdminTraderResource;
use App\Http\Resources\Concerns\PaginatesResponse;
use App\Services\CustomerService;
use App\Services\TraderStatusService;
use App\Services\UserBlockService;
use App\Support\PerPage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Store accounts in the panel. {id} is the user's id; panel accounts are not found.
 */
class CustomerController extends Controller
{
    use PaginatesResponse;

    public function __construct(
        private readonly CustomerService $customers,
        private readonly UserBlockService $blocks,
        private readonly TraderStatusService $traders,
    ) {}

    public function index(CustomerIndexRequest $request): JsonResponse
    {
        return $this->paginated($this->customers->customersQuery($request->filters()), AdminCustomerListItemResource::class, PerPage::ADMIN_MAX, PerPage::ADMIN_DEFAULT);
    }

    public function show(int $id): AdminCustomerResource
    {
        return AdminCustomerResource::make($this->customers->findStoreUser($id));
    }

    public function block(ReasonRequest $request, int $id): AdminCustomerResource
    {
        $this->blocks->block($this->customers->findStoreUser($id), $request->validated('reason'), $request->user());

        return AdminCustomerResource::make($this->customers->findStoreUser($id));
    }

    public function changeEmail(CustomerEmailRequest $request, int $id): AdminCustomerResource
    {
        $this->customers->changeEmail($this->customers->findStoreUser($id), $request->validated('email'));

        return AdminCustomerResource::make($this->customers->findStoreUser($id));
    }

    public function unblock(Request $request, int $id): AdminCustomerResource
    {
        $this->blocks->unblock($this->customers->findStoreUser($id), $request->user());

        return AdminCustomerResource::make($this->customers->findStoreUser($id));
    }

    /**
     * 200 as in the contract, even when the profile is new.
     */
    public function convertToTrader(ShopRequest $request, int $id): JsonResponse
    {
        $profile = $this->traders->convertToTrader($this->customers->findStoreUser($id), $request->validated(), $request->user());

        return AdminTraderResource::make($profile)->response()->setStatusCode(200);
    }
}
