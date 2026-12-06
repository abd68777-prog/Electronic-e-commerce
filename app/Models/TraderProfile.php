<?php

namespace App\Models;

use App\Enums\TraderSource;
use App\Enums\TraderStatus;
use Database\Factories\TraderProfileFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Smartlife\Locations\Models\District;
use Smartlife\Locations\Models\Governorate;

class TraderProfile extends Model
{
    /** @use HasFactory<TraderProfileFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'shop_name',
        'governorate_id',
        'district_id',
        'district_other',
        'address',
        'cr_image_path',
        'status',
        'source',
        'last_reason',
        'submitted_at',
        'decided_at',
        'decided_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => TraderStatus::class,
            'source' => TraderSource::class,
            'submitted_at' => 'datetime',
            'decided_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Governorate, $this>
     */
    public function governorate(): BelongsTo
    {
        return $this->belongsTo(Governorate::class);
    }

    /**
     * @return BelongsTo<District, $this>
     */
    public function district(): BelongsTo
    {
        return $this->belongsTo(District::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /**
     * @return HasMany<TraderStatusHistory, $this>
     */
    public function statusHistory(): HasMany
    {
        return $this->hasMany(TraderStatusHistory::class);
    }
}
