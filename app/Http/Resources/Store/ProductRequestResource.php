<?php

namespace App\Http\Resources\Store;

use App\Models\ProductRequest;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The answer to POST /product-requests.
 *
 * @mixin ProductRequest
 */
class ProductRequestResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return ['id' => $this->id];
    }
}
