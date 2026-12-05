<?php

use App\Support\Money;

it('rounds prices per TD 4.1', function (string $input, string $expected) {
    expect(Money::round($input))->toBe($expected);
})->with([
    '≥20 rounds half up to whole' => ['807.5', '808.00'],
    'below 20 down to quarter' => ['2.85', '2.75'],
    'below 20 up to quarter' => ['4.40', '4.50'],
    'below 20 crossing to 20' => ['19.90', '20.00'],
    'exactly 20' => ['20', '20.00'],
    'quarter half up' => ['0.125', '0.25'],
    // The T01 page lists 19.87→20.00, but under the stated rule (below 20 → nearest quarter,
    // HALF_UP) 19.87 is 0.12 from 19.75 and 0.13 from 20.00. Conflict recorded on the task.
    'just below 20' => ['19.87', '19.75'],
    'down to whole quarter' => ['12.10', '12.00'],
    'already a quarter' => ['3.75', '3.75'],
    '≥20 rounds down' => ['20.49', '20.00'],
    'zero' => ['0', '0.00'],
]);

it('formats to two decimals with half up', function (string|int|float $input, string $expected) {
    expect(Money::format($input))->toBe($expected);
})->with([
    ['1000', '1000.00'],
    [1000, '1000.00'],
    [12.5, '12.50'],
    ['1.005', '1.01'],
    ['1.004', '1.00'],
    ['-1.005', '-1.01'],
    ['-0.001', '0.00'],
]);

it('rejects non-numeric amounts', function () {
    Money::format('12,5');
})->throws(InvalidArgumentException::class);
