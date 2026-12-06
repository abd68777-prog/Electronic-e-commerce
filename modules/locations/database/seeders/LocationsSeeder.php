<?php

namespace Smartlife\Locations\Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Smartlife\Locations\Models\Country;
use Smartlife\Locations\Models\Governorate;

/**
 * Seeds every database/data/*.json file (one file per country). Safe to run again:
 * rows are matched by country code and Arabic name, names and coordinates are refreshed,
 * and settings the admin may have changed (sort, delivery_enabled, is_visible) are only set on insert.
 */
class LocationsSeeder extends Seeder
{
    public function run(): void
    {
        foreach (glob(__DIR__.'/../data/*.json') ?: [] as $file) {
            DB::transaction(fn () => $this->seedCountry($this->readFile($file)));
        }
    }

    /**
     * @param  array{country: array<string, string>, governorates: list<array<string, mixed>>}  $data
     */
    private function seedCountry(array $data): void
    {
        $country = Country::updateOrCreate(
            ['code' => $data['country']['code']],
            [
                'name_ar' => $data['country']['name_ar'],
                'name_en' => $data['country']['name_en'] ?? null,
                'phone_code' => $data['country']['phone_code'],
            ],
        );

        foreach ($data['governorates'] as $index => $row) {
            $governorate = Governorate::firstOrNew(['country_id' => $country->id, 'name_ar' => $row['name_ar']]);
            $governorate->fill([
                'name_en' => $row['name_en'] ?? null,
                'center_lat' => $row['center_lat'] ?? null,
                'center_lng' => $row['center_lng'] ?? null,
            ]);
            if (! $governorate->exists) {
                $governorate->sort = $index + 1;
            }
            $governorate->save();

            foreach ($row['districts'] ?? [] as $districtIndex => $districtRow) {
                $district = $governorate->districts()->firstOrNew(['name_ar' => $districtRow['name_ar']]);
                $district->name_en = $districtRow['name_en'] ?? null;
                if (! $district->exists) {
                    $district->sort = $districtIndex + 1;
                }
                $district->save();
            }
        }
    }

    /**
     * @return array{country: array<string, string>, governorates: list<array<string, mixed>>}
     */
    private function readFile(string $file): array
    {
        $data = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);

        if (! isset($data['country']['code'], $data['governorates'])) {
            throw new RuntimeException("Invalid locations data file [{$file}].");
        }

        return $data;
    }
}
