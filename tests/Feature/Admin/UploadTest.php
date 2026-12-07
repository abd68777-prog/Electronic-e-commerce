<?php

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    $this->withHeader('Accept-Language', '');
    Storage::fake('public');
});

function uploadAs(string $type, string $purpose, ?UploadedFile $file = null): TestResponse
{
    test()->withToken(User::factory()->{$type}()->create()->createToken('admin', ['admin'])->plainTextToken);

    return test()->post(route('admin.uploads.store'), [
        'file' => $file ?? UploadedFile::fake()->image('a.png', 2400, 1200),
        'purpose' => $purpose,
    ], ['Accept' => 'application/json']);
}

it('stores one WebP of at most 1600px and returns its path and url', function () {
    $response = uploadAs('staff', 'banner')->assertCreated();

    $path = $response->json('data.path');
    expect($path)->toMatch('#^uploads/banner/[0-9a-f-]{36}\.webp$#');
    $response->assertJsonPath('data.url', Storage::disk('public')->url($path));

    $info = getimagesizefromstring(Storage::disk('public')->get($path));
    expect([$info[0], $info[1], $info[2]])->toBe([1600, 800, IMAGETYPE_WEBP]);
});

it('keeps the store logo and the QR code at most 800px wide', function () {
    $path = uploadAs('owner', 'shamcash_qr')->assertCreated()->json('data.path');

    expect(getimagesizefromstring(Storage::disk('public')->get($path))[0])->toBe(800);
});

it('allows each purpose to its ability only', function (string $purpose, string $type, int $status) {
    uploadAs($type, $purpose)->assertStatus($status);
})->with([
    'QR code, staff' => ['shamcash_qr', 'staff', 403],
    'store logo, staff' => ['store_logo', 'staff', 403],
    'editor image, staff' => ['editor', 'staff', 201],
    'category image, staff' => ['category', 'staff', 201],
    'store logo, owner' => ['store_logo', 'owner', 201],
]);

it('rejects an unknown purpose and a file that is not an image', function () {
    uploadAs('owner', 'avatar')->assertUnprocessable()->assertJsonValidationErrors('purpose', 'details');
    uploadAs('staff', 'brand', UploadedFile::fake()->createWithContent('logo.png', '<?php echo 1;'))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('file', 'details');

    expect(Storage::disk('public')->allFiles())->toBe([]);
});
