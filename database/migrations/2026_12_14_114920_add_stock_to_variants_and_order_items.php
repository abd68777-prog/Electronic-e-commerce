<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stock per variant (REQ11, the owner's decision): variants.stock_qty, NULL = not tracked (as
 * before). order_items.stock_taken is what confirming the order took off its variant, so a
 * cancellation gives back exactly that.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('variants', function (Blueprint $table) {
            $table->unsignedInteger('stock_qty')->nullable()->after('is_available');
        });

        Schema::table('order_items', function (Blueprint $table) {
            $table->unsignedInteger('stock_taken')->default(0)->after('qty');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropColumn('stock_taken');
        });

        Schema::table('variants', function (Blueprint $table) {
            $table->dropColumn('stock_qty');
        });
    }
};
