<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Services\ProductDisplayService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('products:reindex-search')]
#[Description('Rebuild the search text and display columns of every product')]
class ReindexProductSearch extends Command
{
    public function handle(ProductDisplayService $display): int
    {
        $count = 0;

        Product::query()->chunkById(200, function ($products) use ($display, &$count): void {
            foreach ($products as $product) {
                $display->recompute($product);
                $count++;
            }
        });

        $this->info("Reindexed {$count} products.");

        return self::SUCCESS;
    }
}
