<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A change of the rate the store uses. actor is the panel account that caused it, null for an
 * automatic reading.
 */
class ExchangeRateChange extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'exchange_rate_history';

    /**
     * @var list<string>
     */
    protected $fillable = ['rate', 'source', 'actor_id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['rate' => 'decimal:2'];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
