<?php

use App\Support\SearchNormalizer;

it('normalizes text for search', function (string $input, string $expected) {
    expect(SearchNormalizer::normalize($input))->toBe($expected);
})->with([
    'diacritics and tatweel' => ['أَبْلَـــة', 'ابله'],
    'alef with hamza below and teh marbuta' => ['إطلالة', 'اطلاله'],
    'model number, split and joined' => ['DS-2CD1043', 'ds 2cd1043 ds2cd1043'],
    'hamza seats and alef wasla' => ['مؤشر ضوئي ٱلنور', 'موشر ضويي النور'],
    'arabic and persian digits' => ['A٥٥ و ۱۲', 'a55 و 12'],
    'alef madda and alef maqsura' => ['آلة مستشفى', 'اله مستشفي'],
    'punctuation and spaces' => ["  iPhone 15,  Pro!\tMax ", 'iphone 15 pro max'],
]);
