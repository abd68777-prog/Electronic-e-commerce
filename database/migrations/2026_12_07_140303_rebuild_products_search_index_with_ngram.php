<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The store search (T14) matches Arabic and model-number fragments, so the FULLTEXT index on
 * products.search_text uses the ngram parser (ngram_token_size = 2, MySQL's default).
 *
 * Stopwords are turned off for the session that creates the index: InnoDB keeps the setting of
 * index creation, and with the default list, ngrams such as "on", "to" or "la" would never be
 * indexed ("iphone", "galaxy" would not be found by their prefixes).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        Schema::table('products', fn ($table) => $table->dropFullText('products_search_text_fulltext'));

        DB::statement('SET SESSION innodb_ft_enable_stopword = OFF');

        try {
            DB::statement('ALTER TABLE products ADD FULLTEXT INDEX products_search_text_fulltext (search_text) WITH PARSER ngram');
        } finally {
            DB::statement('SET SESSION innodb_ft_enable_stopword = ON');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        Schema::table('products', function ($table): void {
            $table->dropFullText('products_search_text_fulltext');
            $table->fullText('search_text');
        });
    }
};
