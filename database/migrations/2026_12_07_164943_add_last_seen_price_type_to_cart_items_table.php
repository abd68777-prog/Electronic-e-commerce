<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The price type the customer last saw next to last_seen_unit_price, so a trader reaching the
 * wholesale minimum (retail → wholesale) is not reported as a price change.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cart_items', function (Blueprint $table) {
            $table->string('last_seen_price_type', 16)->nullable()->after('last_seen_unit_price');
        });
    }

    public function down(): void
    {
        Schema::table('cart_items', function (Blueprint $table) {
            $table->dropColumn('last_seen_price_type');
        });
    }
};
