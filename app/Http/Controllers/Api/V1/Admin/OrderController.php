<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\OrderStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Orders\AdminCancelOrderRequest;
use App\Http\Requests\Admin\Orders\AdminOrderIndexRequest;
use App\Http\Requests\Admin\Orders\AdvanceOrderRequest;
use App\Http\Requests\Admin\Orders\OrderNoteRequest;
use App\Http\Requests\Admin\Orders\RejectReceiptRequest;
use App\Http\Requests\Admin\Orders\RevertOrderRequest;
use App\Http\Resources\Admin\AdminOrderListItemResource;
use App\Http\Resources\Admin\AdminOrderResource;
use App\Http\Resources\Admin\OrderNoteResource;
use App\Http\Resources\Concerns\PaginatesResponse;
use App\Models\Order;
use App\Services\Media\PrivateFileService;
use App\Services\Orders\AdminOrderService;
use App\Services\Orders\OrderStateMachine;
use App\Support\PerPage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Orders in the panel. Every transition goes through OrderStateMachine.
 */
class OrderController extends Controller
{
    use PaginatesResponse;

    public function __construct(
        private readonly AdminOrderService $orders,
        private readonly OrderStateMachine $machine,
        private readonly PrivateFileService $files,
    ) {}

    public function index(AdminOrderIndexRequest $request): JsonResponse
    {
        $filters = $request->filters();

        return $this->paginated(
            $this->orders->listQuery($filters),
            AdminOrderListItemResource::class,
            PerPage::ADMIN_MAX,
            PerPage::ADMIN_DEFAULT,
            ['status_counts' => $this->orders->statusCounts($filters)],
        );
    }

    public function show(Order $order): AdminOrderResource
    {
        return AdminOrderResource::make($order);
    }

    public function confirm(Request $request, Order $order): AdminOrderResource
    {
        return AdminOrderResource::make($this->machine->confirm($order, $request->user()));
    }

    public function rejectReceipt(RejectReceiptRequest $request, Order $order): AdminOrderResource
    {
        return AdminOrderResource::make($this->machine->rejectReceipt($order, $request->user(), $request->validated('reason')));
    }

    public function advance(AdvanceOrderRequest $request, Order $order): AdminOrderResource
    {
        return AdminOrderResource::make($this->machine->advance($order, $request->user(), OrderStatus::from($request->validated('to')), $request->boolean('confirm')));
    }

    public function revert(RevertOrderRequest $request, Order $order): AdminOrderResource
    {
        return AdminOrderResource::make($this->machine->revert($order, $request->user(), $request->validated('reason')));
    }

    public function unmarkFraud(Request $request, Order $order): AdminOrderResource
    {
        return AdminOrderResource::make($this->orders->unmarkFraud($order, $request->user()));
    }

    public function cancel(AdminCancelOrderRequest $request, Order $order): AdminOrderResource
    {
        return AdminOrderResource::make($this->orders->cancel(
            $order,
            $request->user(),
            $request->validated('reason'),
            $request->boolean('fraud'),
            $request->boolean('block'),
        ));
    }

    public function addNote(OrderNoteRequest $request, Order $order): JsonResponse
    {
        return OrderNoteResource::make($this->orders->addNote($order, $request->user(), $request->validated('body')))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * A five-minute signed link to one of the order's receipts.
     */
    public function receiptUrl(Order $order, int $receiptId): JsonResponse
    {
        $receipt = $order->receipts()->findOrFail($receiptId);

        return response()
            ->json(['data' => $this->files->temporaryUrl(PrivateFileService::TYPE_RECEIPT, $receipt->id)])
            ->header('Cache-Control', 'private, no-store');
    }
}
