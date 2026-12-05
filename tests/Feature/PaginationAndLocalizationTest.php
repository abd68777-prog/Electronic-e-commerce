<?php

use App\Http\Resources\Concerns\LocalizedName;
use App\Http\Resources\Concerns\PaginatesResponse;
use App\Models\Concerns\Translatable;
use App\Support\PerPage;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Pagination\LengthAwarePaginator;

class ProbeNameResource extends JsonResource
{
    use LocalizedName;

    public function toArray(Request $request): array
    {
        return ['name' => $this->localizedField()];
    }
}

it('caps per_page at 48 for the store and 25 for the admin panel', function () {
    expect(PerPage::store(Request::create('/?per_page=500')))->toBe(48)
        ->and(PerPage::store(Request::create('/?per_page=10')))->toBe(10)
        ->and(PerPage::store(Request::create('/?per_page=abc')))->toBe(20)
        ->and(PerPage::store(Request::create('/')))->toBe(20)
        ->and(PerPage::admin(Request::create('/?per_page=100')))->toBe(25)
        ->and(PerPage::admin(Request::create('/?per_page=0')))->toBe(20);
});

it('localizes model fields with the Translatable trait', function () {
    $model = new class extends Model
    {
        use Translatable;

        protected $guarded = [];
    };
    $model->fill(['name_ar' => 'هاتف', 'name_en' => 'Phone']);

    app()->setLocale('en');
    expect($model->localized('name'))->toBe('Phone');

    $model->name_en = '';
    expect($model->localized('name'))->toBe('هاتف');

    app()->setLocale('ar');
    $model->name_en = 'Phone';
    expect($model->localized('name'))->toBe('هاتف');
});

it('wraps a paginator as {data, meta:{page, per_page, total}}', function () {
    $controller = new class
    {
        use PaginatesResponse;

        public function index(LengthAwarePaginator $p)
        {
            return $this->paginated($p, ProbeNameResource::class);
        }
    };

    $items = collect([(object) ['name_ar' => 'هاتف', 'name_en' => 'Phone']]);
    $response = $controller->index(new LengthAwarePaginator($items, 30, 10, 2));

    expect($response->getData(true))->toBe([
        'data' => [['name' => 'هاتف']],
        'meta' => ['page' => 2, 'per_page' => 10, 'total' => 30],
    ]);
});

it('localizes names with an Arabic fallback', function () {
    $resolve = fn (object $model) => (new ProbeNameResource($model))->resolve();

    app()->setLocale('en');
    expect($resolve((object) ['name_ar' => 'هاتف', 'name_en' => 'Phone']))->toBe(['name' => 'Phone'])
        ->and($resolve((object) ['name_ar' => 'هاتف', 'name_en' => null]))->toBe(['name' => 'هاتف']);

    app()->setLocale('ar');
    expect($resolve((object) ['name_ar' => 'هاتف', 'name_en' => 'Phone']))->toBe(['name' => 'هاتف']);
});
