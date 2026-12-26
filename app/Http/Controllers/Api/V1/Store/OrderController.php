<?php

namespace App\Http\Controllers\Api\V1\Store;

use App\Enums\ActorType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Store\Checkout\PlaceOrderRequest;
use App\Http\Requests\Store\Orders\CancelOrderRequest;
use App\Http\Requests\Store\Orders\UploadReceiptRequest;
use App\Http\Resources\Concerns\PaginatesResponse;
use App\Http\Resources\Store\OrderResource;
use App\Http\Resources\Store\OrderSummaryResource;
use App\Models\Order;
use App\Services\Media\PrivateFileService;
use App\Services\Orders\OrderStateMachine;
use App\Services\Storefront\CheckoutService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The customer's orders in the store. Another user's order (or receipt) is 404 NOT_FOUND.
 */
class OrderController extends Controller
{
    use PaginatesResponse;

    public function __construct(
        private readonly CheckoutService $checkout,
        private readonly OrderStateMachine $orders,
        private readonly PrivateFileService $files,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = $request->user()->orders()
            ->withSum('items', 'qty')
            ->withCount('items')
            ->with(['items' => fn ($items) => $items->select('id', 'order_id', 'image_path')->orderBy('id')->limit(3)])
            ->latest('submitted_at')->latest('id');

        return $this->paginated($query, OrderSummaryResource::class);
    }

    /**
     * 201 for a new order, 200 when the idempotency key was already used by this user.
     */
    public function store(PlaceOrderRequest $request): JsonResponse
    {
        $result = $this->checkout->placeOrder($request->user(), $request->safe()->except('receipt'), $request->file('receipt'));

        return OrderResource::make($result['order'])
            ->response()
            ->setStatusCode($result['created'] ? 201 : 200);
    }

    public function show(Request $request, string $number): OrderResource
    {
        return OrderResource::make($this->own($request, $number));
    }

    public function uploadReceipt(UploadReceiptRequest $request, string $number): OrderResource
    {
        return OrderResource::make($this->orders->uploadReceipt($this->own($request, $number), $request->user(), $request->file('receipt')));
    }

    public function cancel(CancelOrderRequest $request, string $number): OrderResource
    {
        return OrderResource::make($this->orders->cancel($this->own($request, $number), ActorType::Customer, $request->user(), $request->validated('reason')));
    }

    /**
     * A five-minute signed link to the receipt image.
     */
    public function receiptUrl(Request $request, string $number, int $id): JsonResponse
    {
        $receipt = $this->own($request, $number)->receipts()->findOrFail($id);

        return response()
            ->json(['data' => $this->files->temporaryUrl(PrivateFileService::TYPE_RECEIPT, $receipt->id)])
            ->header('Cache-Control', 'private, no-store');
    }

    private function own(Request $request, string $number): Order
    {
        return $request->user()->orders()->where('number', $number)->firstOrFail();
    }
}
