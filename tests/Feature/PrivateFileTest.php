<?php

use App\Enums\TraderStatus;
use App\Models\User;
use App\Services\Media\PrivateFileService;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $this->withHeader('Accept-Language', '');
    Storage::fake('local');

    $this->profile = User::factory()->trader(TraderStatus::Pending)->create()->traderProfile;
    Storage::disk('local')->put('trader-docs/1/cr.jpg', 'image-bytes');
    $this->profile->update(['cr_image_path' => 'trader-docs/1/cr.jpg']);
});

it('serves the file through a link valid for five minutes', function () {
    $link = app(PrivateFileService::class)->temporaryUrl(PrivateFileService::TYPE_TRADER_DOC, $this->profile->id);

    expect($link['expires_at'])->toBe(now()->addMinutes(5)->toIso8601ZuluString());
    expect($this->get($link['url'])->assertOk()->streamedContent())->toBe('image-bytes');

    $this->travel(4)->minutes();
    $this->get($link['url'])->assertOk();

    $this->travel(2)->minutes();
    $this->getJson($link['url'])->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
});

it('refuses a link without a valid signature', function (Closure $tamper) {
    $url = app(PrivateFileService::class)->temporaryUrl(PrivateFileService::TYPE_TRADER_DOC, $this->profile->id)['url'];

    $this->getJson($tamper($url))->assertForbidden();
})->with([
    'changed signature' => [fn (string $url) => preg_replace_callback('/signature=(\w)/', fn (array $m) => 'signature='.($m[1] === '0' ? '1' : '0'), $url)],
    'another id' => [fn (string $url) => str_replace('/trader-doc/', '/receipt/', $url)],
    'no signature' => [fn (string $url) => strtok($url, '?')],
]);
