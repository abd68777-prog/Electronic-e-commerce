<?php

namespace App\Http\Resources\Admin;

use App\Http\Resources\Store\TraderProfileResource;
use App\Models\TraderProfile;
use App\Services\CustomerService;
use App\Services\Media\PrivateFileService;
use Illuminate\Http\Request;

/**
 * AdminTraderDetail: the profile, a five-minute link to the CR image and the status history.
 *
 * @mixin TraderProfile
 */
class AdminTraderResource extends AdminTraderListItemResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $this->resource->loadMissing(['user', 'governorate', 'district', 'statusHistory.actor']);

        return [
            ...parent::toArray($request),
            'profile' => TraderProfileResource::make($this->resource)->resolve($request),
            'cr_image_url' => $this->cr_image_path !== null
                ? app(PrivateFileService::class)->temporaryUrl(PrivateFileService::TYPE_TRADER_DOC, $this->id)['url']
                : null,
            'phone_matches_blocked' => app(CustomerService::class)->phoneMatchesBlocked($this->user),
            'user_status' => $this->user->status->value,
            'history' => $this->statusHistory->sortBy('id')->values()->map(fn ($entry) => [
                'from_status' => $entry->from_status?->value,
                'to_status' => $entry->to_status->value,
                'reason' => $entry->reason,
                'actor' => ['id' => $entry->actor?->id, 'name' => $entry->actor?->name],
                'created_at' => $entry->created_at->toIso8601ZuluString(),
            ])->all(),
        ];
    }
}
