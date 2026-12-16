<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Banners: alt text and dates. Pages: visibility, who saved last, the picture of "about" and whether
 * the customer sees the last update (REQ13). Pages the store shows with content today stay visible.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('banners', function (Blueprint $table) {
            $table->string('alt_ar')->nullable()->after('image_mobile_en');
            $table->string('alt_en')->nullable()->after('alt_ar');
            $table->timestamp('starts_at')->nullable()->after('is_active');
            $table->timestamp('ends_at')->nullable()->after('starts_at');
        });

        Schema::table('pages', function (Blueprint $table) {
            $table->string('image_path')->nullable()->after('content_en');
            $table->boolean('is_visible')->default(false)->after('image_path');
            $table->boolean('show_updated_at')->default(true)->after('is_visible');
            // When the page was shown by itself, which happens once.
            $table->timestamp('auto_shown_at')->nullable()->after('show_updated_at');
            $table->foreignId('updated_by')->nullable()->after('auto_shown_at')->constrained('users')->restrictOnDelete();
        });

        $shown = ['is_visible' => true, 'auto_shown_at' => now()];
        DB::table('pages')->where('key', '<>', 'contact')->whereRaw("TRIM(content_ar) <> ''")->update($shown);

        $store = json_decode((string) DB::table('settings')->where('key', 'store.info')->value('value'), true) ?: [];

        if (filled($store['phone'] ?? null) || filled($store['whatsapp'] ?? null)) {
            DB::table('pages')->insertOrIgnore(['key' => 'contact', 'title_ar' => 'تواصل معنا', 'title_en' => 'Contact us', 'content_ar' => '', 'created_at' => now(), 'updated_at' => now()]);
            DB::table('pages')->where('key', 'contact')->update($shown);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('pages', function (Blueprint $table) {
            $table->dropConstrainedForeignId('updated_by');
            $table->dropColumn(['image_path', 'is_visible', 'show_updated_at', 'auto_shown_at']);
        });
        Schema::table('banners', fn (Blueprint $table) => $table->dropColumn(['alt_ar', 'alt_en', 'starts_at', 'ends_at']));
    }
};
