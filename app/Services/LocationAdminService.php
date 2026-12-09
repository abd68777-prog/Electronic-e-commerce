<?php

namespace App\Services;

use App\Enums\AuditType;
use App\Exceptions\ApiException;
use App\Models\Address;
use App\Models\Order;
use App\Models\TraderProfile;
use App\Services\Catalog\SortService;
use Illuminate\Database\Eloquent\Collection;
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
    public function __construct(private readonly SortService $sorter, private readonly AuditLogger $audit) {}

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
     * A new district goes to the end of its governorate's list.
     *
     * @param  array<string, mixed>  $data
     */
    public function createDistrict(array $data): District
    {
        $sort = (int) District::query()->where('governorate_id', $data['governorate_id'])->max('sort') + 1;

        return DB::transaction(function () use ($data, $sort): District {
            $district = District::query()->create([...$data, 'sort' => $sort])->refresh();
            $this->audit->logCreated(AuditType::Location, 'district.created', $district);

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
     * Districts customers typed as free text on their orders, grouped per governorate after
     * trimming and collapsing spaces (case is folded by the collation), most used first. A text
     * that already names an official district of that governorate is left out.
     *
     * @return list<array{governorate_id: int, governorate_name: string, text: string, count: int}>
     */
    public function customDistricts(?int $governorateId): array
    {
        $text = "REGEXP_REPLACE(TRIM(orders.district_name), '[[:space:]]+', ' ')";

        $rows = Order::query()
            ->toBase()
            ->selectRaw("orders.governorate_id, {$text} AS text, COUNT(*) AS count")
            ->where('orders.district_other', true)
            ->whereRaw("TRIM(COALESCE(orders.district_name, '')) <> ''")
            ->when($governorateId !== null, fn ($query) => $query->where('orders.governorate_id', $governorateId))
            ->whereNotExists(fn ($official) => $official->selectRaw('1')
                ->from('districts')
                ->whereColumn('districts.governorate_id', 'orders.governorate_id')
                ->where(fn ($name) => $name->whereRaw("districts.name_ar = {$text}")->orWhereRaw("districts.name_en = {$text}")))
            ->groupBy('orders.governorate_id', DB::raw($text))
            ->orderByDesc('count')
            ->orderBy('text')
            ->get();

        $governorates = Governorate::query()->whereKey($rows->pluck('governorate_id')->unique())->get()->keyBy('id');

        return $rows->map(fn ($row) => [
            'governorate_id' => (int) $row->governorate_id,
            'governorate_name' => $governorates[$row->governorate_id]->localizedName(),
            'text' => $row->text,
            'count' => (int) $row->count,
        ])->values()->all();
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
