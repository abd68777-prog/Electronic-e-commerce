<?php

namespace App\Http\Resources\Admin;

use App\Models\OrderNote;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * OrderNote: internal, never shown to the customer.
 *
 * @mixin OrderNote
 */
class OrderNoteResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'body' => $this->body,
            'author' => ['id' => $this->user?->id, 'name' => $this->user?->name],
            'created_at' => $this->created_at?->toIso8601ZuluString(),
        ];
    }
}
