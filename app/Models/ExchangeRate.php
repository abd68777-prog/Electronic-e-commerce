<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A USD sell rate in new Syrian pounds read from SP Today (ExchangeRateService).
 */
class ExchangeRate extends Model
{
    public const UPDATED_AT = null;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'rate',
        'provider_updated_at',
        'checked_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'rate' => 'decimal:2',
            'provider_updated_at' => 'datetime',
            'checked_at' => 'datetime',
        ];
    }
}
