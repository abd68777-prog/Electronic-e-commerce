<?php

namespace App\Events;

use App\Models\ProductRequest;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A customer asked for a product the store does not have (REQ20); dispatched after the commit.
 */
class ProductRequested implements ShouldDispatchAfterCommit
{
    use Dispatchable, SerializesModels;

    public function __construct(public ProductRequest $productRequest) {}
}
