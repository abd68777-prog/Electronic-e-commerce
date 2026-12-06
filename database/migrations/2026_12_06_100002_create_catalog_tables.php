<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('parent_id')->nullable()->constrained('categories')->restrictOnDelete();
            $table->string('name_ar', 120);
            $table->string('name_en', 120)->nullable();
            $table->string('slug', 140)->unique();
            $table->string('image_path')->nullable();
            $table->integer('sort')->default(0);
            $table->boolean('is_visible')->default(true);
            $table->decimal('wholesale_discount_pct', 5, 2)->nullable();
            $table->unsignedInteger('wholesale_min_qty')->nullable();
            $this->seoColumns($table);
            $table->timestamps();
        });

        Schema::create('brands', function (Blueprint $table) {
            $table->id();
            $table->string('name_ar', 120);
            $table->string('name_en', 120)->nullable();
            $table->string('slug', 140)->unique();
            $table->string('logo_path')->nullable();
            $table->integer('sort')->default(0);
            $table->boolean('is_visible')->default(true);
            $this->seoColumns($table);
            $table->timestamps();
        });

        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('category_id')->constrained()->restrictOnDelete();
            $table->foreignId('brand_id')->nullable()->index()->constrained()->restrictOnDelete();
            $table->string('name_ar', 200);
            $table->string('name_en', 200)->nullable();
            $table->string('slug', 220)->unique();
            $table->string('model_number', 80)->nullable();
            $table->mediumText('description_ar')->nullable();
            $table->mediumText('description_en')->nullable();
            $table->string('warranty_ar', 120)->nullable();
            $table->string('warranty_en', 120)->nullable();
            $table->boolean('is_featured')->default(false);
            $table->integer('featured_sort')->default(0);
            $table->boolean('is_visible')->default(false);
            $table->boolean('wholesale_excluded')->default(false);
            $table->unsignedInteger('wholesale_min_qty')->nullable();
            $this->seoColumns($table);
            $table->text('search_text');
            $table->unsignedBigInteger('display_variant_id')->nullable();
            $table->decimal('display_retail_price', 10, 2)->nullable()->index();
            $table->decimal('display_compare_at_price', 10, 2)->nullable();
            $table->decimal('display_wholesale_price', 10, 2)->nullable();
            $table->boolean('is_available')->default(false);
            $table->boolean('is_publishable')->default(false);
            $table->timestamp('published_at')->nullable()->index();
            $table->timestamps();

            $table->index(['category_id', 'is_visible']);
            $table->index(['is_featured', 'featured_sort']);
            $table->fullText('search_text');
        });

        Schema::create('option_types', function (Blueprint $table) {
            $table->id();
            $table->string('name_ar', 60);
            $table->string('name_en', 60)->nullable();
            $table->string('display', 16);
            $table->integer('sort')->default(0);
            $table->timestamps();
        });

        Schema::create('option_values', function (Blueprint $table) {
            $table->id();
            $table->foreignId('option_type_id')->constrained()->restrictOnDelete();
            $table->string('name_ar', 60);
            $table->string('name_en', 60)->nullable();
            $table->char('color_hex', 7)->nullable();
            $table->integer('sort')->default(0);
            $table->boolean('is_hidden')->default(false);
            $table->timestamps();

            $table->unique(['option_type_id', 'name_ar']);
        });

        Schema::create('product_option_types', function (Blueprint $table) {
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('option_type_id')->constrained()->restrictOnDelete();
            $table->unsignedTinyInteger('position');

            $table->primary(['product_id', 'position']);
            $table->unique(['product_id', 'option_type_id']);
        });

        Schema::create('variants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->string('combination_key', 64);
            $table->decimal('retail_price', 10, 2)->nullable();
            $table->decimal('wholesale_price', 10, 2)->nullable();
            $table->decimal('compare_at_price', 10, 2)->nullable();
            $table->boolean('is_available')->default(true);
            $table->integer('sort')->default(0);
            $table->string('status', 16)->default('active');
            $table->timestamps();

            $table->unique(['product_id', 'combination_key']);
        });

        Schema::create('variant_values', function (Blueprint $table) {
            $table->foreignId('variant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('option_value_id')->constrained()->restrictOnDelete();

            $table->primary(['variant_id', 'option_value_id']);
        });

        Schema::create('product_images', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('option_value_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('path_base');
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->integer('sort')->default(0);
            $table->timestamps();
        });

        Schema::table('products', function (Blueprint $table) {
            $table->foreign('display_variant_id')->references('id')->on('variants')->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropForeign(['display_variant_id']);
        });

        Schema::dropIfExists('product_images');
        Schema::dropIfExists('variant_values');
        Schema::dropIfExists('variants');
        Schema::dropIfExists('product_option_types');
        Schema::dropIfExists('option_values');
        Schema::dropIfExists('option_types');
        Schema::dropIfExists('products');
        Schema::dropIfExists('brands');
        Schema::dropIfExists('categories');
    }

    private function seoColumns(Blueprint $table): void
    {
        $table->string('seo_title_ar')->nullable();
        $table->string('seo_title_en')->nullable();
        $table->string('seo_desc_ar')->nullable();
        $table->string('seo_desc_en')->nullable();
    }
};
