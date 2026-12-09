<?php

namespace App\Http\Resources\Admin;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

/**
 * ShamcashSettings from the payments.shamcash setting. qr_url is read-only.
 *
 * @property array<string, mixed> $resource
 */
class ShamcashSettingsResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $qr = $this->resource['qr_path'] ?? null;

        return [
            'account_number' => (string) ($this->resource['account_number'] ?? ''),
            'account_name' => (string) ($this->resource['account_name'] ?? ''),
            'qr_path' => $qr,
            'qr_url' => filled($qr) ? Storage::disk('public')->url($qr) : null,
            'instructions_ar' => $this->resource['instructions_ar'] ?? null,
            'instructions_en' => $this->resource['instructions_en'] ?? null,
        ];
    }
}
