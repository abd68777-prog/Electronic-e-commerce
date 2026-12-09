<?php

namespace App\Http\Resources\Admin;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * PaymentSettings.
 *
 * @property array{cod: bool, shamcash: bool} $resource
 */
class PaymentSettingsResource extends JsonResource
{
    /**
     * @return array{cod: bool, shamcash: bool}
     */
    public function toArray(Request $request): array
    {
        return ['cod' => $this->resource['cod'], 'shamcash' => $this->resource['shamcash']];
    }
}
