<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * SP Today could not give a usable rate (no key, unreachable or an unexpected answer). The rate in
 * use stays as it was.
 */
class ExchangeRateUnavailable extends RuntimeException {}
