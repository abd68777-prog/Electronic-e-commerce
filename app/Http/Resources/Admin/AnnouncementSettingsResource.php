<?php

namespace App\Http\Resources\Admin;

use App\Services\AnnouncementService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * AnnouncementSettings. Wraps the array of AnnouncementService::current().
 */
class AnnouncementSettingsResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            // In the contract's order, whatever order the stored JSON has.
            ...array_replace(AnnouncementService::DEFAULTS, $this->resource),
            'messages' => array_map(fn (array $message) => [
                'text_ar' => $message['text_ar'],
                'text_en' => $message['text_en'],
                'link' => $message['link'],
            ], $this->resource['messages']),
        ];
    }
}
