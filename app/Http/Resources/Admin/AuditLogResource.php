<?php

namespace App\Http\Resources\Admin;

use App\Enums\AuditKind;
use App\Models\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * AuditLog, with its type (the screen's filter) and the actor as an ActorRef (null for the system).
 *
 * @mixin AuditLog
 */
class AuditLogResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type->value,
            'actor' => $this->actor ? ['id' => $this->actor->id, 'name' => $this->actor->name] : null,
            'action' => $this->action,
            'kind' => AuditKind::of($this->action)?->value,
            'subject_type' => $this->subject_type,
            'subject_id' => $this->subject_id,
            'subject_label' => $this->resource->currentLabel ?? $this->subject_label,
            'subject_deleted' => $this->resource->subjectDeleted,
            'before' => $this->before === null ? null : (object) $this->before,
            'after' => $this->after === null ? null : (object) $this->after,
            'ip' => $this->ip,
            'user_agent' => $this->user_agent,
            'created_at' => $this->created_at->toIso8601ZuluString(),
        ];
    }
}
