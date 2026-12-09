<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Dashboard\NotificationIndexRequest;
use App\Http\Resources\Admin\AdminNotificationResource;
use App\Services\NotificationService;
use App\Support\PerPage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The current account's notifications. Any admin token; trader.* only with traders.manage.
 */
class NotificationController extends Controller
{
    public function __construct(private readonly NotificationService $notifications) {}

    public function index(NotificationIndexRequest $request): JsonResponse
    {
        $afterId = $request->validated('after_id');
        ['page' => $page, 'unread_count' => $unread] = $this->notifications->list(
            $request->user(),
            $afterId === null ? null : (int) $afterId,
            PerPage::admin($request),
        );

        return response()->json([
            'data' => AdminNotificationResource::collection($page->getCollection())->resolve($request),
            'meta' => [
                'page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'unread_count' => $unread,
            ],
        ]);
    }

    public function read(Request $request, int $id): Response
    {
        $this->notifications->markRead($request->user(), $id);

        return response()->noContent();
    }

    public function readAll(Request $request): Response
    {
        $this->notifications->markAllRead($request->user());

        return response()->noContent();
    }
}
