<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Delivery fee and time per governorate (REQ13). NULL is not set yet; 0.00 is free delivery. The
 * order keeps the fee of the moment it was placed, and its total includes it.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('governorates', function (Blueprint $table) {
            $table->decimal('delivery_fee', 10, 2)->nullable()->after('delivery_enabled');
            $table->unsignedTinyInteger('delivery_days_min')->nullable()->after('delivery_fee');
            $table->unsignedTinyInteger('delivery_days_max')->nullable()->after('delivery_days_min');
        });

        Schema::table('orders', fn (Blueprint $table) => $table->decimal('delivery_fee', 10, 2)->nullable()->after('discount_total'));
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('delivery_fee'));
        Schema::table('governorates', fn (Blueprint $table) => $table->dropColumn(['delivery_fee', 'delivery_days_min', 'delivery_days_max']));
    }
};
