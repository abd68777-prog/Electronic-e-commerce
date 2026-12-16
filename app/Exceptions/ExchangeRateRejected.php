<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * SP Today gave a rate that is not applied by itself: outside the owner's min and max
 * (out_of_bounds), or too far from the last reading (jump), which the owner may confirm.
 */
class ExchangeRateRejected extends RuntimeException
{
    public const OUT_OF_BOUNDS = 'out_of_bounds';

    public const JUMP = 'jump';

    public function __construct(public readonly string $rate, public readonly ?string $previousRate, public readonly string $reason)
    {
        parent::__construct("The SP Today rate {$rate} was not applied ({$reason}).");
    }
}
