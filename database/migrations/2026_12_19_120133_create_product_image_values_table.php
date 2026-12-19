<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * REQ15: a product picture belongs to a combination of option values (at most one per type), not
 * to one value: the red 55" picture shows only for red and 55". No value is a general picture.
 * The single value each picture had becomes its only row.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_image_values', function (Blueprint $table) {
            $table->foreignId('product_image_id')->constrained()->cascadeOnDelete();
            $table->foreignId('option_value_id')->constrained()->restrictOnDelete();

            $table->primary(['product_image_id', 'option_value_id']);
        });

        DB::table('product_image_values')->insertUsing(
            ['product_image_id', 'option_value_id'],
            DB::table('product_images')->whereNotNull('option_value_id')->select('id', 'option_value_id'),
        );

        Schema::table('product_images', function (Blueprint $table) {
            $table->dropConstrainedForeignId('option_value_id');
        });
    }

    public function down(): void
    {
        Schema::table('product_images', function (Blueprint $table) {
            $table->foreignId('option_value_id')->nullable()->after('product_id')->constrained()->restrictOnDelete();
        });

        // One value per picture again: the first, by id.
        DB::table('product_images')->update([
            'option_value_id' => DB::raw('(SELECT MIN(option_value_id) FROM product_image_values WHERE product_image_values.product_image_id = product_images.id)'),
        ]);

        Schema::dropIfExists('product_image_values');
    }
};
