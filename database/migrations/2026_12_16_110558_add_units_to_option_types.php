<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A unit on an option type (REQ13): its values are plain numbers and label_ar/label_en hold the text
 * shown ("128GB"). The unit of an existing type is the one most of its values already end with. A
 * value is turned into a number only when its label comes out exactly as its name is today; any other
 * ("1t") keeps its name, so nothing the store shows changes.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('option_types', function (Blueprint $table) {
            $table->string('unit', 20)->nullable()->after('name_en');
            $table->string('unit_en', 20)->nullable()->after('unit');
            $table->boolean('unit_spaced')->default(false)->after('unit_en');
        });

        Schema::table('option_values', function (Blueprint $table) {
            $table->string('label_ar', 90)->default('')->after('name_en');
            $table->string('label_en', 90)->nullable()->after('label_ar');
        });

        DB::table('option_values')->update(['label_ar' => DB::raw('name_ar'), 'label_en' => DB::raw('name_en')]);

        foreach (DB::table('option_types')->orderBy('id')->pluck('id') as $typeId) {
            $this->suggestUnit((int) $typeId);
        }
    }

    /**
     * Reverse the migrations: the names get the units back.
     */
    public function down(): void
    {
        DB::table('option_values')->update(['name_ar' => DB::raw('label_ar'), 'name_en' => DB::raw('label_en')]);

        Schema::table('option_values', fn (Blueprint $table) => $table->dropColumn(['label_ar', 'label_en']));
        Schema::table('option_types', fn (Blueprint $table) => $table->dropColumn(['unit', 'unit_en', 'unit_spaced']));
    }

    private function suggestUnit(int $typeId): void
    {
        $values = DB::table('option_values')->where('option_type_id', $typeId)->get(['id', 'name_ar', 'name_en']);
        $groups = [];

        foreach ($values as $value) {
            $ar = $this->split($value->name_ar);
            $en = blank($value->name_en) ? null : $this->split($value->name_en);

            // Both languages must be the same number, joined to the unit the same way.
            if ($ar === null || (filled($value->name_en) && ($en === null || $en[0] !== $ar[0] || $en[1] !== $ar[1]))) {
                continue;
            }

            $groups[json_encode([$ar[1], $ar[2], $en[2] ?? null])][$value->id] = $ar[0];
        }

        if ($groups === []) {
            return;
        }

        uasort($groups, fn (array $a, array $b) => count($b) <=> count($a));
        $numbers = reset($groups);

        if (count($numbers) < 2 || count($numbers) * 2 <= $values->count()) {
            return;
        }

        [$space, $unit, $unitEn] = json_decode((string) key($groups), true);
        DB::table('option_types')->where('id', $typeId)->update(['unit' => $unit, 'unit_en' => $unitEn, 'unit_spaced' => $space === ' ']);

        foreach ($numbers as $id => $number) {
            if (! $values->contains(fn (object $other) => $other->id !== $id && $other->name_ar === $number)) {
                DB::table('option_values')->where('id', $id)->update(['name_ar' => $number, 'name_en' => null]);
            }
        }
    }

    /**
     * @return array{0: string, 1: string, 2: string}|null number, space ("" or " ") and unit
     */
    private function split(string $name): ?array
    {
        return preg_match('/^(\d{1,9}(?:\.\d{1,3})?)( ?)([^\d\s].{0,19})$/u', $name, $parts) === 1
            ? [$parts[1], $parts[2], $parts[3]]
            : null;
    }
};
