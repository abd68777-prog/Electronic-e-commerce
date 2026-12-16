<?php

namespace App\Http\Resources\Admin;

use App\Models\User;
use App\Services\StaffService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * StaffMember, from StaffService (invite_sent_at). has_password is false until the invitation is used.
 *
 * @mixin User
 */
class StaffMemberResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $sentAt = $this->password === null ? $this->invite_sent_at : null;

        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'status' => $this->status->value,
            'has_password' => $this->password !== null,
            'invite_sent_at' => $sentAt?->toIso8601ZuluString(),
            'invite_expires_at' => $sentAt?->copy()->addMinutes(StaffService::inviteMinutes())->toIso8601ZuluString(),
            'last_login_at' => $this->last_login_at?->toIso8601ZuluString(),
            'created_at' => $this->created_at->toIso8601ZuluString(),
        ];
    }
}
