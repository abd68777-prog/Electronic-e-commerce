<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The box barcode of a variant (T19B): 8 to 14 digits, unique across all variants, archived ones
     * included. NULLs do not collide.
     */
    public function up(): void
    {
        Schema::table('variants', function (Blueprint $table) {
            $table->string('barcode', 14)->nullable()->unique()->after('combination_key');
        });
    }

    public function down(): void
    {
        Schema::table('variants', function (Blueprint $table) {
            $table->dropUnique(['barcode']);
            $table->dropColumn('barcode');
        });
    }
};
