<?php

namespace App\Http\Resources\Admin;

use App\Models\ProductRequest;
use App\Services\Media\PrivateFileService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * AdminProductRequest: the customer is the account as it is now, the picture a five-minute link.
 *
 * @mixin ProductRequest
 */
class AdminProductRequestResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'description' => $this->description,
            'image_url' => $this->image_path !== null
                ? app(PrivateFileService::class)->temporaryUrl(PrivateFileService::TYPE_PRODUCT_REQUEST, $this->id)['url']
                : null,
            'customer' => ['id' => $this->user->id, 'name' => $this->user->name, 'phone' => $this->user->phone],
            'status' => $this->status->value,
            'created_at' => $this->created_at->toIso8601ZuluString(),
        ];
    }
}
