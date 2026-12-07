<?php

namespace App\Http\Resources\Admin;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * UploadedFile: the stored path (sent later in a form's image field) and its full URL.
 *
 * @property array{path: string, url: string} $resource
 */
class UploadedFileResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'path' => $this->resource['path'],
            'url' => $this->resource['url'],
        ];
    }
}
