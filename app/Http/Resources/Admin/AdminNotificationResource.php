<?php

namespace App\Http\Resources\Admin;

use App\Models\AdminNotification;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

/**
 * AdminNotification; read_at is the current account's (NotificationService::visibleTo).
 *
 * @mixin AdminNotification
 */
class AdminNotificationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $readAt = $this->resource->getAttribute('read_at');

        return [
            'id' => $this->id,
            'type' => $this->type,
            'subject_type' => $this->subject_type,
            'subject_id' => $this->subject_id,
            'data' => (object) ($this->data ?? []),
            'read_at' => $readAt === null ? null : Carbon::parse($readAt)->toIso8601ZuluString(),
            'created_at' => $this->created_at->toIso8601ZuluString(),
        ];
    }
}
