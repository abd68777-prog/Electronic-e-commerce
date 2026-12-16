<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fixed amount coupons, a cap on a percentage, and coupons on wholesale prices (REQ13, the owner's
 * decision). The order keeps a copy of what its coupon was, as it already does for coupon_pct.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('coupons', function (Blueprint $table) {
            $table->string('type', 16)->default('pct')->after('code');
            $table->decimal('pct', 5, 2)->nullable()->change();
            $table->decimal('amount', 10, 2)->nullable()->after('pct');
            $table->decimal('max_discount', 10, 2)->nullable()->after('amount');
            $table->string('applies_to', 16)->default('retail')->after('scope');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->string('coupon_type', 16)->nullable()->after('coupon_code');
            $table->decimal('coupon_amount', 10, 2)->nullable()->after('coupon_pct');
            $table->decimal('coupon_max_discount', 10, 2)->nullable()->after('coupon_amount');
        });
    }

    /**
     * Reverse the migrations. pct stays nullable: a fixed coupon has none.
     */
    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn(['coupon_type', 'coupon_amount', 'coupon_max_discount']));
        Schema::table('coupons', fn (Blueprint $table) => $table->dropColumn(['type', 'amount', 'max_discount', 'applies_to']));
    }
};
