<?php

namespace App\Http\Resources\Admin;

use App\Auth\Abilities;
use App\Enums\OrderStatus;
use App\Http\Resources\Store\OrderResource;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Services\Orders\AdminOrderService;
use App\Services\Orders\OrderStateMachine;
use Illuminate\Http\Request;

/**
 * AdminOrderDetail: the customer's Order plus the panel's fields, the actions the viewer may take,
 * the timeline with who did each step, and the internal notes (oldest first).
 *
 * @mixin Order
 */
class AdminOrderResource extends OrderResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $this->resource->loadMissing(['user', 'statusHistory.actor']);
        $service = app(AdminOrderService::class);

        return [
            ...parent::toArray($request),
            'id' => $this->id,
            'user_id' => $this->user_id,
            'is_fraud' => $this->is_fraud,
            'refund_due' => OrderStateMachine::refundDue($this->resource),
            'revert_to' => $request->user()?->can(Abilities::ORDERS_REVERT) ? app(OrderStateMachine::class)->revertTarget($this->resource)?->value : null,
            'phone_matches_blocked' => $service->phoneMatchesBlocked($this->resource),
            'map_url' => 'https://www.google.com/maps?q='.((float) $this->lat).','.((float) $this->lng),
            'available_actions' => $service->availableActions($this->resource, $request->user()),
            'advance_to' => array_map(fn (OrderStatus $status) => $status->value, $service->advanceTo($this->resource)),
            'admin_timeline' => $this->statusHistory->map(fn (OrderStatusHistory $entry) => [
                'from_status' => $entry->from_status?->value,
                'to_status' => $entry->to_status->value,
                'reason' => $entry->reason,
                'at' => $entry->created_at?->toIso8601ZuluString(),
                'actor_type' => $entry->actor_type->value,
                'actor' => $entry->actor ? ['id' => $entry->actor->id, 'name' => $entry->actor->name] : null,
            ])->all(),
            // orders.notes is the customer's delivery note; the internal notes are the relation.
            'notes' => OrderNoteResource::collection($this->resource->notes()->with('user')->orderBy('id')->get())->resolve($request),
        ];
    }
}
