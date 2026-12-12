<?php

use App\Exceptions\ApiException;
use App\Models\Category;
use App\Models\Product;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

class ConventionsProbeRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'name' => ['required', 'string'],
            'email' => ['required', 'email'],
        ];
    }
}

beforeEach(function () {
    // The Symfony test client sends "Accept-Language: en-us" by default; clear it so
    // requests behave like a client that sends no language preference.
    $this->withHeader('Accept-Language', '');

    Route::middleware('api')->prefix('api/v1')->group(function () {
        Route::post('__probe/validate', fn (ConventionsProbeRequest $request) => ['data' => $request->validated()]);
        Route::get('__probe/business', fn () => throw ApiException::make('COUPON_INVALID', 422, ['code' => 'X1']));
        Route::get('__probe/auth', fn () => ['data' => []])->middleware('auth:sanctum');
        Route::get('__probe/throttle', fn () => ['data' => []])->middleware('throttle:1,1');
        Route::delete('__probe/category/{id}', fn (int $id) => DB::table('categories')->where('id', $id)->delete());
    });
});

it('serves the ping route under /api/v1', function () {
    $this->getJson('/api/v1/__ping')
        ->assertOk()
        ->assertExactJson(['data' => ['pong' => true]]);
});

it('returns NOT_FOUND in the unified shape for unknown routes', function () {
    $this->getJson('/api/v1/does-not-exist')
        ->assertNotFound()
        ->assertExactJson([
            'code' => 'NOT_FOUND',
            'message' => 'العنصر المطلوب غير موجود.',
            'details' => [],
        ]);
});

it('returns NOT_FOUND for unknown routes even without Accept: application/json', function () {
    $this->get('/api/v1/does-not-exist')
        ->assertNotFound()
        ->assertJsonPath('code', 'NOT_FOUND');
});

it('returns VALIDATION_FAILED with per-field details in Arabic by default', function () {
    $response = $this->postJson('/api/v1/__probe/validate', [])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_FAILED')
        ->assertJsonPath('message', 'بعض الحقول غير صحيحة')
        ->assertJsonStructure(['code', 'message', 'details' => ['name', 'email']]);

    expect($response->json('details.name.0'))->toBe('الحقل الاسم مطلوب.')
        ->and($response->json('details.email.0'))->toBe('الحقل البريد الإلكتروني مطلوب.');
});

it('returns validation messages in English with Accept-Language: en', function () {
    $response = $this->postJson('/api/v1/__probe/validate', [], ['Accept-Language' => 'en-US,en;q=0.9'])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_FAILED')
        ->assertJsonPath('message', 'The given data was invalid.');

    expect($response->json('details.name.0'))->toBe('The name field is required.');
});

it('falls back to Arabic for unsupported languages', function () {
    $this->postJson('/api/v1/__probe/validate', [], ['Accept-Language' => 'fr'])
        ->assertJsonPath('message', 'بعض الحقول غير صحيحة');
});

it('renders ApiException with its code, status and details', function () {
    $this->getJson('/api/v1/__probe/business', ['Accept-Language' => 'en'])
        ->assertStatus(422)
        ->assertExactJson([
            'code' => 'COUPON_INVALID',
            'message' => 'The coupon is not valid.',
            'details' => ['code' => 'X1'],
        ]);
});

it('does not log business errors below 500, only server errors', function (int $status, bool $reported) {
    expect(app(ExceptionHandler::class)->shouldReport(ApiException::make('STATE_CONFLICT', $status)))->toBe($reported);
})->with([
    '409' => [409, false],
    '422' => [422, false],
    '502' => [502, true],
]);

it('returns UNAUTHENTICATED for protected routes without a token', function () {
    $this->getJson('/api/v1/__probe/auth')
        ->assertUnauthorized()
        ->assertJsonPath('code', 'UNAUTHENTICATED');
});

it('returns TOO_MANY_REQUESTS with details.retry_after when throttled', function () {
    $this->getJson('/api/v1/__probe/throttle')->assertOk();

    $response = $this->getJson('/api/v1/__probe/throttle')
        ->assertTooManyRequests()
        ->assertJsonPath('code', 'TOO_MANY_REQUESTS');

    expect($response->json('details.retry_after'))->toBeInt()->toBeGreaterThan(0);
});

it('mounts admin routes under /api/v1/admin', function () {
    $this->getJson('/api/v1/admin/does-not-exist')
        ->assertNotFound()
        ->assertJsonPath('code', 'NOT_FOUND');
});

it('answers IN_USE, not 500, when the database refuses a delete because a row still points to it', function () {
    $category = Category::factory()->create();
    Product::factory()->create(['category_id' => $category->id]);

    $this->deleteJson("/api/v1/__probe/category/{$category->id}", [], ['Accept-Language' => 'en'])
        ->assertConflict()
        ->assertExactJson([
            'code' => 'IN_USE',
            'message' => 'This item cannot be deleted because it is in use.',
            'details' => [],
        ]);

    expect($category->fresh())->not->toBeNull();
});
