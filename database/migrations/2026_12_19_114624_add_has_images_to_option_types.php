<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * REQ14: whether a product's pictures change with this option (colours do, a storage size does
 * not). Colours start on; so does any other type whose values already have pictures linked, so
 * no existing link drops out of the picture's menu.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('option_types', function (Blueprint $table) {
            $table->boolean('has_images')->default(false)->after('display');
        });

        DB::table('option_types')
            ->where('display', 'swatch')
            ->orWhereExists(fn ($linked) => $linked->selectRaw('1')
                ->from('product_images')
                ->join('option_values', 'option_values.id', '=', 'product_images.option_value_id')
                ->whereColumn('option_values.option_type_id', 'option_types.id'))
            ->update(['has_images' => true]);
    }

    public function down(): void
    {
        Schema::table('option_types', function (Blueprint $table) {
            $table->dropColumn('has_images');
        });
    }
};
