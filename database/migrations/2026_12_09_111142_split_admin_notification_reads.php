<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * T26: one notification for every panel account, and who read it in admin_notification_reads.
 * The table was never written to before this task, so no rows need moving.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('admin_notifications', function (Blueprint $table) {
            $table->dropForeign(['user_id']);
            $table->dropIndex(['user_id', 'read_at']);
            $table->dropColumn(['user_id', 'read_at']);
            $table->index('created_at');
        });

        Schema::create('admin_notification_reads', function (Blueprint $table) {
            $table->id();
            // Deleting an old notification (T29) deletes who read it.
            $table->foreignId('notification_id')->constrained('admin_notifications')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->timestamp('read_at');

            $table->unique(['notification_id', 'user_id']);
            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_notification_reads');

        Schema::table('admin_notifications', function (Blueprint $table) {
            $table->dropIndex(['created_at']);
            $table->foreignId('user_id')->nullable()->after('id')->constrained()->restrictOnDelete();
            $table->timestamp('read_at')->nullable();
            $table->index(['user_id', 'read_at']);
        });
    }
};
