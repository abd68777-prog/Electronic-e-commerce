<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The item's name on each audit row, kept after the item is deleted, and the browser (REQ13). Old
 * rows take the item's current name, or the name in their own before/after when it is gone.
 */
return new class extends Migration
{
    private const NAMES = [
        'order' => ['orders', 'number'],
        'product' => ['products', 'name_ar'],
        'category' => ['categories', 'name_ar'],
        'brand' => ['brands', 'name_ar'],
        'option_type' => ['option_types', 'name_ar'],
        'option_value' => ['option_values', 'label_ar'],
        'coupon' => ['coupons', 'code'],
        'page' => ['pages', 'title_ar'],
        'banner' => ['banners', 'alt_ar'],
        'governorate' => ['governorates', 'name_ar'],
        'district' => ['districts', 'name_ar'],
        'user' => ['users', 'name'],
        'staff' => ['users', 'name'],
        'trader' => ['users', 'name'],
    ];

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->string('subject_label')->nullable()->after('subject_id');
            $table->string('user_agent', 500)->nullable()->after('ip');
            // The period alone, and the three filters of the audit screen together.
            $table->index('created_at');
            $table->index(['actor_id', 'type', 'created_at']);
        });

        foreach (self::NAMES as $type => [$table, $column]) {
            DB::update("UPDATE audit_logs a JOIN {$table} t ON t.id = a.subject_id SET a.subject_label = t.{$column} WHERE a.subject_type = ? AND a.action NOT LIKE '%.sorted'", [$type]);
        }

        DB::update("UPDATE audit_logs a JOIN variants v ON v.id = a.subject_id JOIN products p ON p.id = v.product_id SET a.subject_label = p.name_ar WHERE a.subject_type = 'variant'");

        foreach (['name_ar', 'number', 'code', 'title_ar', 'name'] as $field) {
            DB::update("UPDATE audit_logs SET subject_label = LEFT(JSON_UNQUOTE(COALESCE(JSON_EXTRACT(`after`, '$.{$field}'), JSON_EXTRACT(`before`, '$.{$field}'))), 255)
                WHERE subject_label IS NULL AND subject_type <> 'setting' AND COALESCE(JSON_TYPE(JSON_EXTRACT(`after`, '$.{$field}')), JSON_TYPE(JSON_EXTRACT(`before`, '$.{$field}'))) = 'STRING'");
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->dropIndex(['created_at']);
            $table->dropIndex(['actor_id', 'type', 'created_at']);
            $table->dropColumn(['subject_label', 'user_agent']);
        });
    }
};
