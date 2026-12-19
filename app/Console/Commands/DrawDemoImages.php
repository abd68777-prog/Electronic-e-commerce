<?php

namespace App\Console\Commands;

use App\Services\Media\DemoProductImages;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Draws the files of the demo products' pictures (path_base under demo/) on the local disk, for a
 * database seeded before the seeder drew them. Safe to run again (it overwrites).
 */
#[Signature('demo:images')]
#[Description('Draw the demo products\' pictures on the local disk')]
class DrawDemoImages extends Command
{
    public function handle(DemoProductImages $images): int
    {
        if (! $images->canWrite()) {
            $this->error('Demo pictures are drawn on the local disk only: set MEDIA_DRIVER=local.');

            return self::FAILURE;
        }

        $this->info('Drew '.$images->writeAll().' demo pictures.');

        return self::SUCCESS;
    }
}
