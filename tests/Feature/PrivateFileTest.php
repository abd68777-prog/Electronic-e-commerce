<?php

use App\Enums\TraderStatus;
use App\Models\PaymentReceipt;
use App\Models\ProductRequest;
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

describe('called on the address inside the server (REQ23)', function () {
    beforeEach(function () {
        config(['app.url' => 'https://api.smartlife.test/']);
        $this->withToken(User::factory()->owner()->create()->createToken('admin', ['admin'])->plainTextToken);
    });

    it('links to the public address, where the picture opens', function (Closure $link) {
        $url = $link->call($this);

        expect($url)->toStartWith('https://api.smartlife.test/api/v1/files/');
        expect($this->get($url)->assertOk()->streamedContent())->toBe('image-bytes');
        $this->getJson(preg_replace('/expires=\d+/', 'expires='.now()->addYear()->timestamp, $url))->assertForbidden();
    })->with([
        'a payment receipt' => [function () {
            $receipt = PaymentReceipt::factory()->create(['path' => 'trader-docs/1/cr.jpg']);

            return $this->getJson("http://127.0.0.1:8001/api/v1/admin/orders/{$receipt->order_id}/receipts/{$receipt->id}")->assertOk()->json('data.url');
        }],
        'a commercial register picture' => [fn () => $this->getJson("http://127.0.0.1:8001/api/v1/admin/traders/{$this->profile->user_id}")->assertOk()->json('data.cr_image_url')],
        'the picture of a product request' => [function () {
            ProductRequest::factory()->create(['image_path' => 'trader-docs/1/cr.jpg']);

            return $this->getJson('http://127.0.0.1:8001/api/v1/admin/product-requests')->assertOk()->json('data.0.image_url');
        }],
    ]);
});
