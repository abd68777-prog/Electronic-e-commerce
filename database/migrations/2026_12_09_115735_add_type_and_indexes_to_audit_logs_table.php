<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * T28: the audit type (the screen's filter), subject_type at 32 characters, and the indexes for
 * the filters. The table is still empty, so type needs no backfill.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->string('type', 16)->after('actor_id');
            $table->string('subject_type', 32)->change();

            $table->index(['type', 'created_at']);
            $table->index(['actor_id', 'created_at']);
            $table->index(['subject_type', 'subject_id']);
        });
    }

    public function down(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->dropIndex(['type', 'created_at']);
            $table->dropIndex(['subject_type', 'subject_id']);
        });

        Schema::table('audit_logs', function (Blueprint $table) {
            // actor_id keeps an index for its foreign key.
            $table->index('actor_id');
            $table->dropIndex(['actor_id', 'created_at']);
            $table->dropColumn('type');
            $table->string('subject_type', 64)->change();
        });
    }
};
