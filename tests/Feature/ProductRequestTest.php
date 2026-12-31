<?php

use App\Enums\AuditType;
use App\Enums\ProductRequestStatus;
use App\Enums\UserStatus;
use App\Models\AdminNotification;
use App\Models\AuditLog;
use App\Models\ProductRequest;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    $this->withHeader('Accept-Language', '');
    Storage::fake('local');
    Storage::fake('public');
});

/**
 * @param  array<string, mixed>  $data
 */
function askFor(User $user, array $data): TestResponse
{
    app('auth')->forgetGuards();

    return test()->withToken($user->createToken('store', ['store'])->plainTextToken)
        ->post('/api/v1/product-requests', $data, ['Accept' => 'application/json']);
}

function requestsPanelAs(string $type = 'staff'): void
{
    app('auth')->forgetGuards();
    test()->withToken(User::factory()->{$type}()->create()->createToken('admin', ['admin'])->plainTextToken);
}

/**
 * A JPEG phone photo lying on its side (orientation 6), with GPS data in its EXIF.
 */
function phonePhoto(int $width, int $height): UploadedFile
{
    $image = imagecreatetruecolor($width, $height);
    ob_start();
    imagejpeg($image);
    $jpeg = ob_get_clean();
    // Two entries, orientation and the GPS block, then the GPS block: its latitude reference, N.
    $exif = "Exif\0\0MM\0*\0\0\0\x08\0\x02"
        ."\x01\x12\0\x03\0\0\0\x01\0\x06\0\0"
        ."\x88\x25\0\x04\0\0\0\x01\0\0\0\x26"
        ."\0\0\0\0"
        ."\0\x01\0\x01\0\x02\0\0\0\x02N\0\0\0\0\0\0\0";

    return UploadedFile::fake()->createWithContent('photo.jpg', substr($jpeg, 0, 2)."\xFF\xE1".pack('n', strlen($exif) + 2).$exif.substr($jpeg, 2));
}

describe('store', function () {
    it('takes a description and tells the staff', function () {
        $user = User::factory()->customer()->create(['name' => 'أحمد']);

        $response = askFor($user, ['description' => '  سماعة JBL  '])->assertCreated();

        $productRequest = ProductRequest::query()->sole();
        $response->assertExactJson(['data' => ['id' => $productRequest->id]]);
        expect($productRequest->only(['user_id', 'description', 'image_path', 'status']))
            ->toBe(['user_id' => $user->id, 'description' => 'سماعة JBL', 'image_path' => null, 'status' => ProductRequestStatus::New]);

        $notification = AdminNotification::query()->sole();
        expect($notification->only(['type', 'subject_type', 'subject_id', 'data']))->toBe([
            'type' => 'product_request.created', 'subject_type' => 'product_request', 'subject_id' => $productRequest->id, 'data' => ['customer_name' => 'أحمد'],
        ]);
        requestsPanelAs();
        $this->getJson(route('admin.notifications.index'))->assertOk()->assertJsonPath('data.0.type', 'product_request.created');
    });

    it('keeps the picture private, upright and without its location', function () {
        $photo = phonePhoto(2000, 1000);
        expect(exif_read_data($photo->getRealPath()))->toHaveKeys(['Orientation', 'GPSLatitudeRef']);

        askFor(User::factory()->trader()->create(), ['image' => $photo])->assertCreated();

        $path = ProductRequest::query()->sole()->image_path;
        $contents = Storage::disk('local')->get($path);
        $size = getimagesizefromstring($contents);
        expect([$size[0], $size[1], $size[2]])->toBe([1000, 2000, IMAGETYPE_WEBP])
            ->and($contents)->not->toContain('Exif')->not->toContain('EXIF')
            ->and(Storage::disk('public')->allFiles())->toBe([]);

        requestsPanelAs();
        $url = $this->getJson(route('admin.product-requests.index'))->assertOk()->json('data.0.image_url');
        expect($this->get($url)->assertOk()->streamedContent())->toBe($contents);
        $this->getJson(strtok($url, '?'))->assertForbidden();
        $this->travel(6)->minutes();
        $this->getJson($url)->assertForbidden();
    });

    it('refuses wrong values and stores nothing', function (array $data, string $key) {
        askFor(User::factory()->customer()->create(), $data)->assertUnprocessable()->assertJsonValidationErrors($key, 'details');

        expect(ProductRequest::query()->count())->toBe(0)
            ->and(Storage::disk('local')->allFiles())->toBe([]);
    })->with([
        'nothing' => [[], 'description'],
        'only spaces' => [['description' => '   '], 'description'],
        'a tag' => [['description' => '<b>سماعة</b>'], 'description'],
        'a long description' => [['description' => str_repeat('ا', 501)], 'description'],
        'a GIF' => [fn () => ['image' => UploadedFile::fake()->image('a.gif')], 'image'],
        'a script named as a picture' => [fn () => ['image' => UploadedFile::fake()->createWithContent('a.png', '<?php echo 1;')], 'image'],
        'more than 5 MB' => [fn () => ['image' => UploadedFile::fake()->image('a.png')->size(5121)], 'image'],
        'a long side' => [fn () => ['image' => UploadedFile::fake()->image('a.png', 7001, 10)], 'image'],
        'too many pixels' => [fn () => ['image' => UploadedFile::fake()->image('a.png', 5001, 5000)], 'image'],
    ]);

    it('asks for a phone when the account has none, and saves it', function () {
        $user = User::factory()->customer()->create(['phone' => null]);
        User::factory()->customer()->create(['phone' => '+963944000111']);

        askFor($user, ['description' => 'سماعة'])->assertUnprocessable()->assertJsonValidationErrors('phone', 'details');
        askFor($user, ['description' => 'سماعة', 'phone' => '0944000111'])->assertUnprocessable()
            ->assertJsonValidationErrors(['phone' => __('auth.phone_taken', locale: 'ar')], 'details');
        expect($user->refresh()->phone)->toBeNull();

        askFor($user, ['description' => 'سماعة', 'phone' => '0944 123 456'])->assertCreated();
        expect($user->refresh()->phone)->toBe('+963944123456');
        askFor($user, ['description' => 'شاحن'])->assertCreated();
    });

    it('takes 5 successful requests in 24 hours per account', function () {
        $this->travelTo('2026-12-20 08:00:00');
        $user = User::factory()->customer()->create();
        askFor($user, ['description' => 'منتج'])->assertCreated();
        askFor($user, [])->assertUnprocessable();
        $this->travelTo('2026-12-20 20:00:00');
        foreach (range(1, 4) as $ignored) {
            askFor($user, ['description' => 'منتج'])->assertCreated();
        }

        askFor($user, ['image' => UploadedFile::fake()->image('a.png')])
            ->assertTooManyRequests()
            ->assertHeader('Retry-After', 12 * 3600)
            ->assertJsonPath('code', 'TOO_MANY_REQUESTS')
            ->assertJsonPath('details.retry_after', 12 * 3600);
        expect(Storage::disk('local')->allFiles())->toBe([]);
        askFor(User::factory()->customer()->create(), ['description' => 'منتج'])->assertCreated();

        $this->travelTo('2026-12-21 08:00:00');
        askFor($user, ['description' => 'منتج'])->assertCreated();
        askFor($user, ['description' => 'منتج'])->assertTooManyRequests();
    });

    it('refuses a guest and a blocked account', function () {
        $this->postJson('/api/v1/product-requests', ['description' => 'منتج'])->assertUnauthorized();

        askFor(User::factory()->customer()->create(['status' => UserStatus::Blocked]), ['description' => 'منتج'])
            ->assertForbidden()->assertJsonPath('code', 'ACCOUNT_BLOCKED');
        expect(ProductRequest::query()->count())->toBe(0);
    });
});

describe('panel', function () {
    it('lists the newest first with the account as it is now', function () {
        $user = User::factory()->customer()->create(['name' => 'قديم', 'phone' => null]);
        [$old, $new] = ProductRequest::factory()->count(2)->for($user)->create(['description' => 'سماعة']);
        $user->update(['name' => 'جديد', 'phone' => '+963944123456']);
        requestsPanelAs();

        $this->getJson(route('admin.product-requests.index', ['per_page' => 1]))->assertOk()->assertExactJson([
            'data' => [[
                'id' => $new->id,
                'description' => 'سماعة',
                'image_url' => null,
                'customer' => ['id' => $user->id, 'name' => 'جديد', 'phone' => '+963944123456'],
                'status' => 'new',
                'created_at' => $new->created_at->toIso8601ZuluString(),
            ]],
            'meta' => ['page' => 1, 'per_page' => 1, 'total' => 2, 'status_counts' => ['new' => 2, 'available' => 0, 'declined' => 0]],
        ]);
        $this->getJson(route('admin.product-requests.index', ['per_page' => 1, 'page' => 2]))->assertJsonPath('data.0.id', $old->id);
    });

    it('filters by status and search, and counts the statuses of the search', function () {
        $ahmad = User::factory()->customer()->create(['name' => 'أحمد', 'phone' => '+963944123456']);
        $other = User::factory()->customer()->create(['name' => 'سامر', 'phone' => '+963955000000']);
        $new = ProductRequest::factory()->for($ahmad)->create(['description' => 'سماعة 100%']);
        $declined = ProductRequest::factory()->for($ahmad)->create(['description' => null, 'status' => ProductRequestStatus::Declined]);
        $charger = ProductRequest::factory()->for($other)->create(['description' => 'شاحن 100']);
        requestsPanelAs();
        $ids = fn (array $filters): array => $this->getJson(route('admin.product-requests.index', $filters))->assertOk()->json('data.*.id');

        expect($ids(['q' => 'أحمد']))->toBe([$declined->id, $new->id])
            ->and($ids(['q' => '0944 123']))->toBe([$declined->id, $new->id])
            ->and($ids(['q' => 'شاحن']))->toBe([$charger->id])
            ->and($ids(['q' => '100%']))->toBe([$new->id])
            ->and($ids(['status' => 'declined']))->toBe([$declined->id]);
        $this->getJson(route('admin.product-requests.index', ['q' => 'أحمد', 'status' => 'new']))
            ->assertJsonPath('data.*.id', [$new->id])
            ->assertJsonPath('meta.status_counts', ['new' => 1, 'available' => 0, 'declined' => 1]);
        $this->getJson(route('admin.product-requests.index', ['status' => 'done']))->assertUnprocessable();
    });

    it('moves to any status and audits only a change', function () {
        $productRequest = ProductRequest::factory()->create(['description' => 'سماعة']);
        requestsPanelAs();

        foreach (['declined', 'available', 'available', 'new'] as $status) {
            $this->patchJson(route('admin.product-requests.update', $productRequest), ['status' => $status])
                ->assertOk()->assertJsonPath('data.status', $status)->assertJsonPath('data.customer.id', $productRequest->user_id);
        }
        $this->patchJson(route('admin.product-requests.update', $productRequest), ['status' => 'done'])
            ->assertUnprocessable()->assertJsonValidationErrors('status', 'details');

        $logs = AuditLog::query()->where('action', 'product_request.updated')->orderBy('id')->get();
        expect($logs)->toHaveCount(3)
            ->and($logs[0]->only(['type', 'subject_id', 'subject_label', 'before', 'after']))->toBe([
                'type' => AuditType::Customer, 'subject_id' => $productRequest->id, 'subject_label' => 'سماعة',
                'before' => ['status' => 'new'], 'after' => ['status' => 'declined'],
            ]);
    });

    it('deletes a request with its picture', function () {
        askFor(User::factory()->customer()->create(['name' => 'أحمد']), ['image' => UploadedFile::fake()->image('a.png')])->assertCreated();
        $productRequest = ProductRequest::query()->sole();
        Storage::disk('local')->assertExists($productRequest->image_path);
        requestsPanelAs();

        $this->deleteJson(route('admin.product-requests.destroy', $productRequest))->assertNoContent();

        Storage::disk('local')->assertMissing($productRequest->image_path);
        expect(ProductRequest::query()->count())->toBe(0)
            ->and(AuditLog::query()->sole()->only(['type', 'action', 'subject_label']))
            ->toBe(['type' => AuditType::Customer, 'action' => 'product_request.deleted', 'subject_label' => 'أحمد']);
        $this->patchJson(route('admin.product-requests.update', $productRequest->id), ['status' => 'new'])
            ->assertNotFound()->assertJsonPath('details.deleted_at', fn (?string $at) => $at !== null);
    });
});
