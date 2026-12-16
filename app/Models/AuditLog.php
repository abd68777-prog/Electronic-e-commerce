<?php

namespace App\Models;

use App\Enums\AuditType;
use Database\Factories\AuditLogFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One panel action (T28). Append-only: a saved row is never updated or deleted.
 */
class AuditLog extends Model
{
    /** @use HasFactory<AuditLogFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    /** The item's name now, and whether it is gone: set by AuditSubjects::attach() when read. */
    public ?string $currentLabel = null;

    public bool $subjectDeleted = false;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'actor_id',
        'type',
        'action',
        'subject_type',
        'subject_id',
        'subject_label',
        'before',
        'after',
        'ip',
        'user_agent',
    ];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Audit logs are append-only.'));
        static::deleting(fn () => throw new LogicException('Audit logs are append-only.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => AuditType::class,
            'subject_id' => 'integer',
            'before' => 'array',
            'after' => 'array',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
