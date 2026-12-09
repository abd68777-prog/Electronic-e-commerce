<?php

namespace App\Models;

use Database\Factories\AdminNotificationFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One panel notification for every admin account; who read it is in admin_notification_reads.
 * Deleted after 90 days by model:prune (their reads go with them, cascadeOnDelete).
 */
class AdminNotification extends Model
{
    /** @use HasFactory<AdminNotificationFactory> */
    use HasFactory;

    use MassPrunable;

    public const KEEP_DAYS = 90;

    public const UPDATED_AT = null;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'type',
        'subject_type',
        'subject_id',
        'data',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'subject_id' => 'integer',
            'data' => 'array',
            'read_at' => 'datetime',
        ];
    }

    /**
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::query()->where('created_at', '<', now()->subDays(self::KEEP_DAYS));
    }

    /**
     * @return HasMany<AdminNotificationRead, $this>
     */
    public function reads(): HasMany
    {
        return $this->hasMany(AdminNotificationRead::class, 'notification_id');
    }
}
