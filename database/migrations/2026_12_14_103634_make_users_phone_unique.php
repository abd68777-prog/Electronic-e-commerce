<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One account per phone number (REQ9, the owner's decision): a blocked account keeps its number too.
 * Several NULLs are allowed. Accounts that already share a phone stop the migration with their list,
 * so someone decides which account keeps the number.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $shared = DB::table('users')
            ->whereNotNull('phone')
            ->groupBy('phone')
            ->havingRaw('COUNT(*) > 1')
            ->selectRaw('phone, GROUP_CONCAT(id ORDER BY id) as ids')
            ->get();

        if ($shared->isNotEmpty()) {
            $list = $shared->map(fn (object $row) => "{$row->phone} (users {$row->ids})")->implode(', ');

            throw new RuntimeException("Some accounts share a phone number; change or clear it on all but one, then migrate again: {$list}");
        }

        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['phone']);
            $table->unique('phone');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['phone']);
            $table->index('phone');
        });
    }
};
