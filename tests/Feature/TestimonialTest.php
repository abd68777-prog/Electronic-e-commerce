<?php

use App\Enums\AuditType;
use App\Jobs\RevalidateStorefront;
use App\Models\AuditLog;
use App\Models\Testimonial;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $this->withHeader('Accept-Language', '');
    Storage::fake('public');
    $this->withToken(User::factory()->staff()->create()->createToken('admin', ['admin'])->plainTextToken);
});

/**
 * Uploads a picture for a review and returns its path.
 */
function reviewPicture(int $width = 600, int $height = 1300): string
{
    return test()->post(route('admin.uploads.store'), [
        'file' => UploadedFile::fake()->image('chat.png', $width, $height),
        'purpose' => 'testimonial',
    ], ['Accept' => 'application/json'])->assertCreated()->json('data.path');
}

/**
 * @return list<array<string, mixed>>
 */
function homeReviews(): array
{
    return test()->getJson('/api/v1/home')->assertOk()->json('data.testimonials');
}

it('adds a new review first, active, with its line breaks', function () {
    $old = Testimonial::factory()->create();

    $response = $this->postJson(route('admin.testimonials.store'), ['name' => 'أحمد', 'text' => "وصلني الطلب\nشكراً"])->assertCreated();

    $id = $response->json('data.id');
    $response->assertExactJson(['data' => [
        'id' => $id, 'name' => 'أحمد', 'city' => null, 'text' => "وصلني الطلب\nشكراً", 'image_path' => null, 'product_id' => null,
        'is_active' => true, 'sort' => 0, 'image' => null, 'product' => null,
    ]]);
    expect($this->getJson(route('admin.testimonials.index'))->assertOk()->json('data.*.id'))->toBe([$id, $old->id]);
});

it('needs a text or a picture, after a PATCH too', function () {
    $this->postJson(route('admin.testimonials.store'), ['name' => 'أحمد', 'text' => ''])
        ->assertUnprocessable()->assertJsonValidationErrors('text', 'details');

    $textOnly = Testimonial::factory()->create(['text' => 'شكراً']);
    $this->patchJson(route('admin.testimonials.update', $textOnly), ['text' => null])
        ->assertUnprocessable()->assertJsonValidationErrors('text', 'details');
    $this->patchJson(route('admin.testimonials.update', $textOnly), ['is_active' => false])
        ->assertOk()->assertJsonPath('data.text', 'شكراً')->assertJsonPath('data.is_active', false);

    $this->patchJson(route('admin.testimonials.update', $textOnly), ['text' => null, 'image_path' => reviewPicture()])
        ->assertOk()->assertJsonPath('data.text', null);
    $this->patchJson(route('admin.testimonials.update', $textOnly), ['image_path' => null])
        ->assertUnprocessable()->assertJsonValidationErrors('text', 'details');
});

it('refuses wrong values', function (array $data, string $key) {
    $this->postJson(route('admin.testimonials.store'), ['text' => 'شكراً', ...$data])
        ->assertUnprocessable()->assertJsonValidationErrors($key, 'details');
    expect(Testimonial::query()->count())->toBe(0);
})->with([
    'a tag in the text' => [['text' => '<b>شكراً</b>'], 'text'],
    'a tag in the name' => [['name' => '<i>أحمد</i>'], 'name'],
    'a long text' => [['text' => str_repeat('ا', 601)], 'text'],
    'a long name' => [['name' => str_repeat('ا', 61)], 'name'],
    'a tag in the city' => [['city' => '<i>حلب</i>'], 'city'],
    'a long city' => [['city' => str_repeat('ا', 61)], 'city'],
    'a product that does not exist' => [['product_id' => 999999], 'product_id'],
    'a picture of another purpose' => [['image_path' => 'uploads/banner/a.webp'], 'image_path'],
    'a picture that was not uploaded' => [['image_path' => 'uploads/testimonial/a.webp'], 'image_path'],
]);

it('resizes a tall picture by width only and returns its size', function () {
    $path = reviewPicture(1700, 3400);

    $image = $this->postJson(route('admin.testimonials.store'), ['image_path' => $path])->assertCreated()->json('data.image');

    $stored = getimagesizefromstring(Storage::disk('public')->get($path));
    expect([$stored[0], $stored[1]])->toBe([1600, 3200])
        ->and([$image['width'], $image['height']])->toBe([1600, 3200])
        ->and(homeReviews()[0]['image'])->toBe($image);
});

it('refuses a picture taller than WebP can hold', function () {
    $this->post(route('admin.uploads.store'), [
        'file' => UploadedFile::fake()->image('chat.png', 10, 16001),
        'purpose' => 'testimonial',
    ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('file', 'details');
});

it('deletes the picture that is replaced or whose review is deleted, unless another review uses it', function () {
    [$first, $second] = [reviewPicture(), reviewPicture()];
    $review = Testimonial::factory()->create(['image_path' => $first]);

    $this->patchJson(route('admin.testimonials.update', $review), ['image_path' => $second])->assertOk();
    Storage::disk('public')->assertMissing($first)->assertExists($second);

    $twin = Testimonial::factory()->create(['image_path' => $second]);
    $this->deleteJson(route('admin.testimonials.destroy', $review))->assertNoContent();
    Storage::disk('public')->assertExists($second);

    $this->deleteJson(route('admin.testimonials.destroy', $twin))->assertNoContent();
    Storage::disk('public')->assertMissing($second);
    expect(Testimonial::query()->count())->toBe(0);
});

it('shows the active reviews on the home page in the saved order, 20 at most', function () {
    expect(homeReviews())->toBe([]);

    [$first, $second, $hidden] = [
        Testimonial::factory()->create(['name' => null]),
        Testimonial::factory()->create(),
        Testimonial::factory()->create(['is_active' => false]),
    ];
    $this->putJson(route('admin.testimonials.sort'), ['ids' => [$hidden->id, $second->id, $first->id]])->assertNoContent();

    $reviews = homeReviews();
    expect(array_column($reviews, 'id'))->toBe([$second->id, $first->id])
        ->and($reviews[1])->toBe(['id' => $first->id, 'name' => null, 'city' => null, 'text' => $first->text, 'image' => null, 'product' => null]);

    Testimonial::factory()->count(20)->create(['sort' => 9]);
    expect(homeReviews())->toHaveCount(20);
});

it('audits every change and refreshes the home page', function () {
    config(['smartlife.revalidate.url' => 'https://store.test/api/revalidate']);
    Queue::fake([RevalidateStorefront::class]);
    $other = Testimonial::factory()->create();

    $id = $this->postJson(route('admin.testimonials.store'), ['text' => 'شكراً'])->assertCreated()->json('data.id');
    $this->patchJson(route('admin.testimonials.update', $id), ['name' => 'أحمد'])->assertOk();
    $this->putJson(route('admin.testimonials.sort'), ['ids' => [$other->id, $id]])->assertNoContent();
    $this->deleteJson(route('admin.testimonials.destroy', $id))->assertNoContent();

    $logs = AuditLog::query()->orderBy('id')->get();
    expect($logs->pluck('action')->all())->toBe(['testimonial.created', 'testimonial.updated', 'testimonial.sorted', 'testimonial.deleted'])
        ->and($logs->every(fn (AuditLog $log): bool => $log->type === AuditType::Content))->toBeTrue();
    Queue::assertPushed(RevalidateStorefront::class, 4);
    Queue::assertNotPushed(RevalidateStorefront::class, fn (RevalidateStorefront $job): bool => $job->tags !== ['home']);
});
