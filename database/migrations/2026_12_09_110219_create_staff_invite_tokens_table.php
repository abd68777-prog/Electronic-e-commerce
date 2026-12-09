<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Staff invitation tokens (password broker staff_invites, valid 48 hours). Kept apart from
 * password_reset_tokens so a reset link never gets the invitation's longer lifetime.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('staff_invite_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_invite_tokens');
    }
};
