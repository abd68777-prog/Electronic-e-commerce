<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The panel's order list sorts every page by submitted_at (with or without filters), and the
 * custom districts report groups the free-text district names per governorate.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->index('submitted_at');
            $table->index(['district_other', 'governorate_id']);
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['submitted_at']);
            $table->dropIndex(['district_other', 'governorate_id']);
        });
    }
};
