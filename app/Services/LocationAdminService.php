<?php

namespace App\Services;

use App\Enums\AuditType;
use App\Exceptions\ApiException;
use App\Models\Address;
use App\Models\DistrictAlias;
use App\Models\IgnoredDistrict;
use App\Models\Order;
use App\Models\TraderProfile;
use App\Services\Catalog\SortService;
use App\Support\DistrictName;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Smartlife\Locations\Models\District;
use Smartlife\Locations\Models\Governorate;

/**
 * Governorates and districts in the panel. The fourteen governorates are fixed: only their
 * delivery switch, order and names change. A district used by an order, a saved address or a
 * trader profile cannot be deleted or moved to another governorate (409 IN_USE); it is hidden
 * instead. The public location lists are not cached yet, so there is nothing to clear (T29).
 */
class LocationAdminService
{
    public function __construct(private readonly SortService $sorter, private readonly AuditLogger $audit, private readonly DistrictMatcher $matcher) {}

    /**
     * @return Collection<int, Governorate>
     */
    public function governorates(): Collection
    {
        return Governorate::query()->withCount('districts')->ordered()->get();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateGovernorate(Governorate $governorate, array $data): Governorate
    {
        DB::transaction(function () use ($governorate, $data): void {
            $governorate->update($data);
            $this->audit->logChanges(AuditType::Location, 'governorate.updated', $governorate);
        });

        return $governorate->loadCount('districts');
    }

    /**
     * Visible and hidden districts of one governorate, in their order.
     *
     * @return Collection<int, District>
     */
    public function districts(int $governorateId): Collection
    {
        return District::query()->where('governorate_id', $governorateId)->ordered()->get();
    }

    /**
     * A new district goes to the end of its governorate's list. The orders that typed its name, or
     * from_text (a typed text the owner corrected), are linked to it.
     *
     * @param  array<string, mixed>  $data
     */
    public function createDistrict(array $data): District
    {
        $sort = (int) District::query()->where('governorate_id', $data['governorate_id'])->max('sort') + 1;
        $fromText = $data['from_text'] ?? null;
        unset($data['from_text']);

        return DB::transaction(function () use ($data, $sort, $fromText): District {
            $district = District::query()->create([...$data, 'sort' => $sort])->refresh();
            $this->audit->logCreated(AuditType::Location, 'district.created', $district);
            $this->matcher->linkOrders($district, $this->matcher->keys($district));

            if ($fromText !== null) {
                $this->adopt($district, DistrictName::tidy($fromText));
            }

            return $district;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateDistrict(District $district, array $data): District
    {
        $moves = isset($data['governorate_id']) && (int) $data['governorate_id'] !== $district->governorate_id;

        DB::transaction(function () use ($district, $data, $moves): void {
            if ($moves) {
                $this->assertUnused(District::query()->lockForUpdate()->findOrFail($district->id));
                $data['sort'] = (int) District::query()->where('governorate_id', $data['governorate_id'])->max('sort') + 1;
                // Its aliases were texts of the old governorate.
                DistrictAlias::query()->where('district_id', $district->id)->delete();
            }

            $district->update($data);
            $this->audit->logChanges(AuditType::Location, 'district.updated', $district);
        });

        return $district->refresh();
    }

    public function deleteDistrict(District $district): void
    {
        DB::transaction(function () use ($district): void {
            $this->assertUnused(District::query()->lockForUpdate()->findOrFail($district->id));
            $district->delete();
            $this->audit->logDeleted(AuditType::Location, 'district.deleted', $district);
        });
    }

    /**
     * The ids must be every district of one governorate, otherwise VALIDATION_FAILED on ids.
     *
     * @param  list<int>  $ids
     */
    public function sortDistricts(array $ids): void
    {
        $governorateId = District::query()->whereKey($ids[0])->value('governorate_id');

        if ($governorateId === null) {
            throw ValidationException::withMessages(['ids' => __('catalog.sort_ids_mismatch')]);
        }

        $this->sorter->apply(District::query()->where('governorate_id', $governorateId), $ids, AuditType::Location, $governorateId);
    }

    /**
     * Districts customers typed as free text on their orders and that are not linked to an official
     * one, grouped per governorate by how they compare (DistrictName), most used first, each shown as
     * it is typed most. A text that is exactly an official name is left out. Ignored texts are left
     * out too, or are the only ones with $ignored.
     *
     * @return list<array{governorate_id: int, governorate_name: string, text: string, count: int}>
     */
    public function customDistricts(?int $governorateId, bool $ignored = false): array
    {
        $rows = Order::query()
            ->toBase()
            ->selectRaw('governorate_id, district_name AS text, COUNT(*) AS count')
            ->where('district_other', true)
            ->whereRaw("TRIM(COALESCE(district_name, '')) <> ''")
            ->when($governorateId !== null, fn ($query) => $query->where('governorate_id', $governorateId))
            ->groupBy('governorate_id', 'district_name')
            ->get()
            ->each(fn (object $row) => $row->text = DistrictName::tidy($row->text));

        $governorates = Governorate::query()->with('districts')->whereKey($rows->pluck('governorate_id')->unique())->get()->keyBy('id');
        $hidden = IgnoredDistrict::query()->whereIn('governorate_id', $governorates->keys())->get()
            ->mapWithKeys(fn (IgnoredDistrict $text) => ["{$text->governorate_id}|{$text->text_key}" => true]);
        $official = $governorates->map(fn (Governorate $governorate) => $governorate->districts
            ->flatMap(fn (District $district) => [$district->name_ar, $district->name_en])
            ->filter()
            ->map(fn (string $name) => mb_strtolower($name))
            ->all());

        return $rows
            ->reject(fn (object $row) => in_array(mb_strtolower($row->text), $official[$row->governorate_id], true))
            ->groupBy(fn (object $row) => $row->governorate_id.'|'.DistrictName::key($row->text))
            ->filter(fn (SupportCollection $group, string $key) => $hidden->has($key) === $ignored)
            ->map(fn (SupportCollection $group) => [
                'governorate_id' => (int) $group->first()->governorate_id,
                'governorate_name' => $governorates[$group->first()->governorate_id]->localizedName(),
                'text' => $group->sortByDesc('count')->first()->text,
                'count' => (int) $group->sum('count'),
            ])
            ->sortBy([['count', 'desc'], ['text', 'asc']])
            ->values()
            ->all();
    }

    /**
     * Links the orders that typed this text to the district, and keeps the text as its alias, so the
     * next order that types it is linked by itself.
     *
     * @return int How many orders were linked
     */
    public function mergeText(District $district, string $text): int
    {
        return DB::transaction(function () use ($district, $text): int {
            $text = DistrictName::tidy($text);
            $linked = $this->adopt($district, $text);
            $this->audit->log(AuditType::Location, 'district.merged', $district, null, ['text' => $text, 'linked_orders' => $linked]);

            return $linked;
        });
    }

    public function ignoreText(int $governorateId, string $text): void
    {
        $text = DistrictName::tidy($text);

        DB::transaction(function () use ($governorateId, $text): void {
            $row = IgnoredDistrict::query()->firstOrCreate(['governorate_id' => $governorateId, 'text_key' => DistrictName::key($text)], ['text' => $text]);

            if ($row->wasRecentlyCreated) {
                $this->audit->log(AuditType::Location, 'district.text_ignored', 'governorate', null, ['text' => $text], $governorateId);
            }
        });
    }

    public function restoreText(int $governorateId, string $text): void
    {
        DB::transaction(function () use ($governorateId, $text): void {
            if (IgnoredDistrict::query()->where('governorate_id', $governorateId)->where('text_key', DistrictName::key($text))->delete() > 0) {
                $this->audit->log(AuditType::Location, 'district.text_restored', 'governorate', null, ['text' => DistrictName::tidy($text)], $governorateId);
            }
        });
    }

    /**
     * Links the orders that typed the text, and remembers it unless it already compares equal to the
     * district's own name.
     */
    private function adopt(District $district, string $text): int
    {
        $key = DistrictName::key($text);

        if (! in_array($key, $this->matcher->keys($district), true)) {
            DistrictAlias::query()->updateOrCreate(
                ['governorate_id' => $district->governorate_id, 'text_key' => $key],
                ['district_id' => $district->id, 'text' => $text],
            );
        }

        IgnoredDistrict::query()->where('governorate_id', $district->governorate_id)->where('text_key', $key)->delete();

        return $this->matcher->linkOrders($district, [$key]);
    }

    private function assertUnused(District $district): void
    {
        $counts = [
            'orders_count' => Order::query()->where('district_id', $district->id)->count(),
            'addresses_count' => Address::query()->where('district_id', $district->id)->count(),
            'traders_count' => TraderProfile::query()->where('district_id', $district->id)->count(),
        ];

        if (array_sum($counts) > 0) {
            throw ApiException::make('IN_USE', 409, $counts);
        }
    }
}
