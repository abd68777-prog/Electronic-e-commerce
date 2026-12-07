<?php

namespace App\Services\Catalog;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Applies a SortRequest: `sort` follows the position of each id.
 */
class SortService
{
    /**
     * The ids must be exactly the members of the group (same level, same option type…),
     * otherwise VALIDATION_FAILED on `ids`.
     *
     * @param  Builder<Model>  $group
     * @param  list<int>  $ids
     */
    public function apply(Builder $group, array $ids): void
    {
        $members = (clone $group)->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();
        $sent = collect($ids)->map(fn ($id) => (int) $id)->sort()->values()->all();

        if ($members !== $sent) {
            throw ValidationException::withMessages(['ids' => __('catalog.sort_ids_mismatch')]);
        }

        // One statement for the whole group. The ids are integers that matched the group.
        $ids = array_map('intval', array_values($ids));
        $cases = implode(' ', array_map(fn (int $id, int $position) => "WHEN {$id} THEN {$position}", $ids, array_keys($ids)));

        (clone $group)->whereKey($ids)->update([
            'sort' => DB::raw('CASE '.$group->getModel()->getQualifiedKeyName().' '.$cases.' END'),
        ]);
    }
}
