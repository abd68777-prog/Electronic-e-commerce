<?php

use App\Support\PersonalData;

it('masks customers data in a text', function (string $text, string $masked) {
    expect(PersonalData::mask($text))->toBe($masked);
})->with([
    'an international phone' => ['Call +963944123456 now', 'Call [phone] now'],
    'a local phone with spaces' => ['Call 0944 123 456.', 'Call [phone].'],
    'a phone without its zero' => ['phone=944123456', 'phone=[phone]'],
    'an email' => ['Mail to sami.k+shop@example.co.uk failed', 'Mail to [email] failed'],
    'an address' => ['from 10.20.30.40:443', 'from [ip]:443'],
    'the query of a failed query' => [
        "SQLSTATE[42S22]: Unknown column 'x' (Connection: mysql, SQL: insert into `users` (`name`)\nvalues (Sami))",
        "SQLSTATE[42S22]: Unknown column 'x' (Connection: mysql)",
    ],
    'the token of the Telegram bot' => ['POST https://api.telegram.org/bot123456789:AAE-x_y/sendMessage', 'POST https://api.telegram.org/bot[token]/sendMessage'],
    'the value of a duplicate entry' => ["Duplicate entry 'Sami' for key 'users.name'", "Duplicate entry '[value]' for key 'users.name'"],
]);

it('keeps what helps to find a problem', function (string $text) {
    expect(PersonalData::mask($text))->toBe($text);
})->with([
    'an order number' => 'Order SL-10001 is not found',
    'a time' => 'Last heartbeat at 2026-12-31T09:15:20Z, 301 seconds ago',
    'a version' => 'Laravel 13.46.0',
    'an id' => 'No query results for model [App\\Models\\Product] 1234567',
]);

it('masks inside arrays and never keeps an object', function () {
    expect(PersonalData::maskAll(['a' => ['b' => 'x@example.com'], 'n' => 5, 'o' => new ArrayObject(['0944123456'])]))
        ->toBe(['a' => ['b' => '[email]'], 'n' => 5, 'o' => 'ArrayObject']);
});
