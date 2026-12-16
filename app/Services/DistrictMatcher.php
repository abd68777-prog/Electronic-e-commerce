<?php

namespace App\Services;

use App\Models\DistrictAlias;
use App\Models\Order;
use App\Support\DistrictName;
use Smartlife\Locations\Models\District;

/**
 * Links the district names customers type to official districts (REQ13). The order keeps the text
 * the customer typed; only district_id and district_other change.
 */
class DistrictMatcher
{
    /**
     * The district a typed name means: the one official name that compares equal, else its alias.
     */
    public function match(int $governorateId, string $text): ?District
    {
        $key = DistrictName::key($text);

        if ($key === '') {
            return null;
        }

        $named = District::query()->where('governorate_id', $governorateId)->get()
            ->filter(fn (District $district) => in_array($key, $this->keys($district), true));

        if ($named->isNotEmpty()) {
            return $named->count() === 1 ? $named->first() : null;
        }

        $districtId = DistrictAlias::query()->where('governorate_id', $governorateId)->where('text_key', $key)->value('district_id');

        return $districtId === null ? null : District::query()->find($districtId);
    }

    /**
     * Links the orders of the district's governorate whose typed name is one of these.
     *
     * @param  list<string>  $keys
     * @return int How many orders were linked
     */
    public function linkOrders(District $district, array $keys): int
    {
        $typed = Order::query()->where('governorate_id', $district->governorate_id)->where('district_other', true);
        $texts = (clone $typed)->whereNotNull('district_name')->distinct()->pluck('district_name')
            ->filter(fn (string $text) => in_array(DistrictName::key($text), $keys, true))
            ->values();

        return $texts->isEmpty() ? 0 : $typed->whereIn('district_name', $texts)->update(['district_id' => $district->id, 'district_other' => false]);
    }

    /**
     * @return list<string>
     */
    public function keys(District $district): array
    {
        return array_values(array_filter([DistrictName::key($district->name_ar), DistrictName::key((string) $district->name_en)]));
    }
}
