<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Links an order to its official district, so a district used by orders cannot be deleted or
 * moved (T23). Existing orders are linked by their copied Arabic name within the governorate.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('district_id')->nullable()->after('governorate_name')->constrained()->restrictOnDelete();
        });

        DB::statement(<<<'SQL'
            UPDATE orders
            JOIN districts ON districts.governorate_id = orders.governorate_id AND districts.name_ar = orders.district_name
            SET orders.district_id = districts.id
            WHERE orders.district_other = 0
            SQL);
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('district_id');
        });
    }
};
