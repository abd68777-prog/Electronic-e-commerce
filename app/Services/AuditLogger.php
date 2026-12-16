<?php

namespace App\Services;

use App\Enums\AuditKind;
use App\Enums\AuditType;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/**
 * Writes the audit log (T28) for every panel action that changes data. Call it inside the
 * action's transaction, so a failed action leaves no row. The actor is the signed-in panel
 * account (null for the system), and the ip and browser come from the current request.
 *
 * before and after hold only the fields that changed. Passwords, tokens and secrets never go in.
 */
class AuditLogger
{
    public const TIMEZONE = 'Asia/Damascus';

    /** Keys containing one of these are never logged. */
    private const SECRET_KEYS = ['password', 'token', 'secret'];

    /** Bookkeeping columns left out of every diff and snapshot. */
    private const IGNORED = ['id', 'created_at', 'updated_at'];

    public function __construct(private readonly AuditSubjects $subjects) {}

    /**
     * @param  Model|string  $subject  The model, or a subject_type (order, staff, setting…) with $subjectId
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    public function log(AuditType $type, string $action, Model|string $subject, ?array $before = null, ?array $after = null, ?int $subjectId = null): AuditLog
    {
        $actor = Auth::user();
        $label = $this->subjects->labelFor($subject, $subjectId, $action, $before ?? $after);
        $inConsole = app()->runningInConsole() && ! app()->runningUnitTests();

        if ($subject instanceof Model) {
            $subjectId ??= $subject->getKey();
            $subject = Str::snake(class_basename($subject));
        }

        return AuditLog::query()->create([
            'actor_id' => $actor instanceof User && $actor->isAdminUser() ? $actor->id : null,
            'type' => $type,
            'action' => $action,
            'subject_type' => $subject,
            'subject_id' => $subjectId,
            'subject_label' => $label,
            'before' => $this->clean($before),
            'after' => $this->clean($after),
            'ip' => $inConsole ? null : request()->ip(),
            'user_agent' => $inConsole ? null : (mb_substr((string) request()->userAgent(), 0, 500) ?: null),
        ]);
    }

    /**
     * The audit screen: newest first, filtered by actor, type, kind, Damascus dates (from the start
     * of `from` to the end of `to`, converted to UTC) and the item's name. q finds every row of an
     * item that had this name in any row, so also the rows from before or after it was renamed.
     *
     * @param  array{actor?: int, type?: string, kind?: string, q?: string, from?: string, to?: string}  $filters
     * @return Builder<AuditLog>
     */
    public function listQuery(array $filters): Builder
    {
        return AuditLog::query()
            ->with('actor:id,name')
            ->when(isset($filters['actor']), fn (Builder $query) => $query->where('actor_id', $filters['actor']))
            ->when(isset($filters['type']), fn (Builder $query) => $query->where('type', $filters['type']))
            ->when(isset($filters['kind']), fn (Builder $query) => $query->whereIn('action', AuditKind::from($filters['kind'])->actions()))
            ->when(filled($filters['q'] ?? null), function (Builder $query) use ($filters): void {
                $like = '%'.addcslashes(trim($filters['q']), '%_\\').'%';
                $query->where(fn (Builder $match) => $match->where('subject_label', 'like', $like)
                    ->orWhere(fn (Builder $sameItem) => $sameItem
                        ->whereNotLike('action', '%.sorted')
                        // A list of the items found once, not a subquery per row: 100k rows in 0.2s, not 8s.
                        ->whereRaw("(subject_type, subject_id) IN (SELECT named.subject_type, named.subject_id FROM audit_logs AS named WHERE named.subject_label LIKE ? AND named.action NOT LIKE '%.sorted')", [$like])));
            })
            ->when(isset($filters['from']), fn (Builder $query) => $query->where('created_at', '>=', Carbon::parse($filters['from'], self::TIMEZONE)->startOfDay()->utc()))
            ->when(isset($filters['to']), fn (Builder $query) => $query->where('created_at', '<=', Carbon::parse($filters['to'], self::TIMEZONE)->endOfDay()->utc()))
            ->orderByDesc('id');
    }

    /**
     * Logs the fields the model's last save changed; nothing when none did.
     *
     * @param  list<string>|null  $only
     * @param  list<string>  $except
     */
    public function logChanges(AuditType $type, string $action, Model $model, ?array $only = null, array $except = []): ?AuditLog
    {
        [$before, $after] = $this->changes($model, $only, $except);

        return $after === [] ? null : $this->log($type, $action, $model, $before, $after);
    }

    /**
     * @param  list<string>  $except
     */
    public function logCreated(AuditType $type, string $action, Model $model, array $except = []): AuditLog
    {
        return $this->log($type, $action, $model, null, $this->snapshot($model, $except));
    }

    /**
     * @param  list<string>  $except
     */
    public function logDeleted(AuditType $type, string $action, Model $model, array $except = []): AuditLog
    {
        return $this->log($type, $action, $model, $this->snapshot($model, $except));
    }

    /**
     * The order of a sorted group, before and after.
     *
     * @param  list<int>  $before
     * @param  list<int>  $after
     */
    public function logSorted(AuditType $type, string $action, string $subjectType, array $before, array $after, ?int $subjectId = null): ?AuditLog
    {
        return $before === $after ? null : $this->log($type, $action, $subjectType, ['ids' => $before], ['ids' => $after], $subjectId);
    }

    /**
     * The fields the model's last save changed, before and after, with their casts. Read it right
     * after save(), before anything saves the same instance again.
     *
     * @param  list<string>|null  $only  Keep only these fields
     * @param  list<string>  $except  Leave these fields out
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    public function changes(Model $model, ?array $only = null, array $except = []): array
    {
        $keys = array_keys(Arr::except($model->getChanges(), [...self::IGNORED, ...$except]));

        if ($only !== null) {
            $keys = array_values(array_intersect($keys, $only));
        }

        $previous = (clone $model)->setRawAttributes(array_merge($model->getAttributes(), $model->getPrevious()));

        return [$this->serialize($previous, $keys), $this->serialize($model, $keys)];
    }

    /**
     * The model's fields, for a row it created or deleted.
     *
     * @param  list<string>  $except
     * @return array<string, mixed>
     */
    public function snapshot(Model $model, array $except = []): array
    {
        return Arr::except($model->attributesToArray(), [...self::IGNORED, ...$except]);
    }

    /**
     * The keys whose values differ between two arrays (settings groups), before and after.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    public function diff(array $before, array $after): array
    {
        // Plain JSON values, so an object and the array it was stored as compare equal.
        [$before, $after] = json_decode(json_encode([$before, $after], JSON_THROW_ON_ERROR), true);

        $keys = array_values(array_filter(
            array_unique([...array_keys($before), ...array_keys($after)]),
            fn (string|int $key) => ($before[$key] ?? null) !== ($after[$key] ?? null),
        ));

        return [
            array_combine($keys, array_map(fn ($key) => $before[$key] ?? null, $keys)),
            array_combine($keys, array_map(fn ($key) => $after[$key] ?? null, $keys)),
        ];
    }

    /**
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    private function serialize(Model $model, array $keys): array
    {
        $values = (clone $model)->makeVisible($keys)->only($keys);

        return json_decode(json_encode($values, JSON_THROW_ON_ERROR), true);
    }

    /**
     * @param  array<string, mixed>|null  $values
     * @return array<string, mixed>|null
     */
    private function clean(?array $values): ?array
    {
        if ($values === null) {
            return null;
        }

        $clean = [];

        foreach ($values as $key => $value) {
            if (is_string($key) && Str::contains(Str::lower($key), self::SECRET_KEYS)) {
                continue;
            }

            $clean[$key] = is_array($value) ? $this->clean($value) : $value;
        }

        return $clean === [] ? null : $clean;
    }
}
