<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the owner decided about the district names customers type (REQ13): an alias of an official
 * district, or ignored. text_key is the text as compared (App\Support\DistrictName).
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('district_aliases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('district_id')->constrained()->cascadeOnDelete();
            $table->foreignId('governorate_id')->constrained()->restrictOnDelete();
            $table->string('text', 120);
            $table->string('text_key', 190);
            $table->timestamps();

            $table->unique(['governorate_id', 'text_key']);
        });

        Schema::create('ignored_districts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('governorate_id')->constrained()->restrictOnDelete();
            $table->string('text', 120);
            $table->string('text_key', 190);
            $table->timestamps();

            $table->unique(['governorate_id', 'text_key']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ignored_districts');
        Schema::dropIfExists('district_aliases');
    }
};
