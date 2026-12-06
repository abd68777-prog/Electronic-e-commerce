<?php

namespace App\Models;

use App\Enums\TraderStatus;
use Database\Factories\TraderStatusHistoryFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TraderStatusHistory extends Model
{
    /** @use HasFactory<TraderStatusHistoryFactory> */
    use HasFactory;

    protected $table = 'trader_status_history';

    public const UPDATED_AT = null;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'trader_profile_id',
        'from_status',
        'to_status',
        'reason',
        'actor_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'from_status' => TraderStatus::class,
            'to_status' => TraderStatus::class,
        ];
    }

    /**
     * @return BelongsTo<TraderProfile, $this>
     */
    public function traderProfile(): BelongsTo
    {
        return $this->belongsTo(TraderProfile::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
