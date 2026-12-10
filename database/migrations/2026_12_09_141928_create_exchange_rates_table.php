<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The USD sell rate in new Syrian pounds read from SP Today: a row each time it changes,
     * checked_at each time it is read again unchanged.
     */
    public function up(): void
    {
        Schema::create('exchange_rates', function (Blueprint $table) {
            $table->id();
            $table->decimal('rate', 12, 2);
            $table->timestamp('provider_updated_at')->nullable();
            $table->timestamp('checked_at');
            $table->timestamp('created_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exchange_rates');
    }
};
