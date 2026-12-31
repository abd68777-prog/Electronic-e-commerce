<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * REQ22: where the customer lives and what they bought. A deleted product leaves the review.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('testimonials', function (Blueprint $table) {
            $table->string('city', 60)->nullable()->after('name');
            $table->foreignId('product_id')->nullable()->after('image_path')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('testimonials', function (Blueprint $table) {
            $table->dropConstrainedForeignId('product_id');
            $table->dropColumn('city');
        });
    }
};
