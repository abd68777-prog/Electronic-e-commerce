<?php

namespace App\Services\Catalog;

use App\Enums\AuditType;
use App\Services\AuditLogger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Applies a SortRequest: `sort` follows the position of each id. A new order is audited as
 * {subject}.sorted with the ids before and after.
 */
class SortService
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * The ids must be exactly the members of the group (same level, same option type…),
     * otherwise VALIDATION_FAILED on `ids`.
     *
     * @param  Builder<Model>  $group
     * @param  list<int>  $ids
     * @param  int|null  $scopeId  The group's owner (parent category, option type, product, governorate)
     */
    public function apply(Builder $group, array $ids, AuditType $type, ?int $scopeId = null): void
    {
        $members = (clone $group)->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();
        $sent = collect($ids)->map(fn ($id) => (int) $id)->sort()->values()->all();

        if ($members !== $sent) {
            throw ValidationException::withMessages(['ids' => __('catalog.sort_ids_mismatch')]);
        }

        // One statement for the whole group. The ids are integers that matched the group.
        $ids = array_map('intval', array_values($ids));
        $cases = implode(' ', array_map(fn (int $id, int $position) => "WHEN {$id} THEN {$position}", $ids, array_keys($ids)));
        $subject = Str::snake(class_basename($group->getModel()));

        DB::transaction(function () use ($group, $ids, $cases, $type, $subject, $scopeId): void {
            $before = (clone $group)->orderBy('sort')->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();

            (clone $group)->whereKey($ids)->update([
                'sort' => DB::raw('CASE '.$group->getModel()->getQualifiedKeyName().' '.$cases.' END'),
            ]);

            $this->audit->logSorted($type, "{$subject}.sorted", $subject, $before, $ids, $scopeId);
        });
    }
}
