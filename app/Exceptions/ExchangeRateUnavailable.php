<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * SP Today could not give a usable rate (no key, unreachable, unexpected answer, or a change too
 * large to apply on its own). The rate in use stays as it was.
 */
class ExchangeRateUnavailable extends RuntimeException {}
