<?php

use App\Services\HtmlSanitizer;
use Illuminate\Support\Facades\Storage;

function sanitize(string $html): ?string
{
    return app(HtmlSanitizer::class)->clean($html);
}

it('removes scripts, event attributes, javascript links, styles and iframes', function () {
    $clean = sanitize('<p onclick="steal()">نص <a href="javascript:alert(1)">رابط</a></p><script>alert(1)</script>'
        .'<style>p{}</style><iframe src="https://example.com"></iframe>');

    expect($clean)->toBe('<p>نص <a>رابط</a></p>');
});

it('keeps headings, lists, tables and allowed styles', function () {
    $html = '<h2>المواصفات</h2><h3>الشاشة</h3><ul><li>واحد</li></ul><ol><li>اثنان</li></ol>'
        .'<blockquote>اقتباس</blockquote><table><tbody><tr><td>خلية</td></tr></tbody></table><hr />';

    expect(sanitize($html))->toBe($html);
    expect(sanitize('<span style="color:#FF0000;font-size:40px;text-align:center;">ملوّن</span>'))
        ->toBe('<span style="color:#FF0000;text-align:center;">ملوّن</span>');
});

it('marks external links and allows mailto and tel', function () {
    expect(sanitize('<a href="https://example.com/x" target="_blank">x</a>'))
        ->toBe('<a href="https://example.com/x" target="_blank" rel="noopener nofollow">x</a>');
    expect(sanitize('<a href="'.config('smartlife.store_url').'/ar/p/1">x</a>'))
        ->toBe('<a href="'.config('smartlife.store_url').'/ar/p/1">x</a>');
    expect(sanitize('<a href="mailto:a@example.com">m</a> <a href="tel:+963911111111">t</a> <a href="ftp://x.com">f</a>'))
        ->toBe('<a href="mailto:a@example.com">m</a> <a href="tel:+963911111111">t</a> <a>f</a>');
});

it('keeps images from the public storage only', function () {
    $own = Storage::disk('public')->url('uploads/editor/a.webp');

    expect(sanitize('<img src="'.$own.'" alt="a" /><img src="https://evil.example/a.png" alt="b" />'))
        ->toBe('<img src="'.$own.'" alt="a" />');
});
