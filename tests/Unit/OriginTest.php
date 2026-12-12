<?php

use App\Support\Origin;

it('reduces a URL to the origin a browser sends', function (string $url, string $origin) {
    expect(Origin::fromUrl($url))->toBe($origin);
})->with([
    'panel under /admin' => ['https://smartlife.sy/admin', 'https://smartlife.sy'],
    'trailing slash' => ['http://localhost:3000/', 'http://localhost:3000'],
    'keeps the port' => ['http://localhost:3000/admin', 'http://localhost:3000'],
    'lower case' => ['HTTPS://SmartLife.sy/Admin', 'https://smartlife.sy'],
    'spaces from a comma list' => [' https://extra.example ', 'https://extra.example'],
    'not a URL' => ['', ''],
]);
