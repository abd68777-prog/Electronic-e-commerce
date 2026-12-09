<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * When one admin account read one notification.
 */
class AdminNotificationRead extends Model
{
    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $fillable = ['notification_id', 'user_id', 'read_at'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['read_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<AdminNotification, $this>
     */
    public function notification(): BelongsTo
    {
        return $this->belongsTo(AdminNotification::class, 'notification_id');
    }
}
