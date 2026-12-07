<?php

namespace App\Http\Resources\Store;

use App\Enums\PaymentMethod;
use App\Http\Resources\Concerns\LocalizedName;
use App\Support\ImageUrls;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * PaymentInfo. Wraps the array of CheckoutService::paymentInfo(); shamcash is null while disabled.
 */
class PaymentInfoResource extends JsonResource
{
    use LocalizedName;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $shamcash = $this->resource['shamcash'];

        return [
            'methods' => array_map(fn (PaymentMethod $method) => $method->value, $this->resource['methods']),
            'shamcash' => $shamcash === null ? null : [
                'account_number' => (string) ($shamcash['account_number'] ?? ''),
                'account_name' => (string) ($shamcash['account_name'] ?? ''),
                'qr' => ImageUrls::fromUpload($shamcash['qr_path'] ?? null),
                'instructions' => $this->localized($shamcash['instructions_ar'] ?? null, $shamcash['instructions_en'] ?? null) ?: null,
            ],
        ];
    }
}
