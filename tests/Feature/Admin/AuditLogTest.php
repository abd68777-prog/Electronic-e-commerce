<?php

use App\Enums\AuditKind;
use App\Enums\AuditType;
use App\Enums\OrderStatus;
use App\Enums\TraderStatus;
use App\Models\AuditLog;
use App\Models\Brand;
use App\Models\Category;
use App\Models\OptionType;
use App\Models\OptionValue;
use App\Models\Order;
use App\Models\Product;
use App\Models\TraderProfile;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\CouponService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Smartlife\Locations\Models\Governorate;

beforeEach(function () {
    $this->withHeader('Accept-Language', '');
    Mail::fake();
});

/**
 * Signs in as the owner or a staff member (reusing the single owner).
 */
function auditPanel(string $type = 'owner'): User
{
    app('auth')->forgetGuards();
    $admin = User::query()->where('type', $type)->first() ?? User::factory()->{$type}()->create(['name' => $type === 'owner' ? 'المالك' : 'سارة']);
    test()->withToken($admin->createToken('admin', ['admin'])->plainTextToken);

    return $admin;
}

it('logs an order confirmation with the status before and after, the staff member and the ip', function () {
    $staff = auditPanel('staff');
    $order = Order::factory()->create(['status' => OrderStatus::PendingConfirmation]);

    $this->postJson(route('admin.orders.confirm', $order))->assertOk();

    $log = AuditLog::query()->sole();
    expect($log->type)->toBe(AuditType::Order)
        ->and($log->action)->toBe('order.confirm')
        ->and($log->subject_type)->toBe('order')
        ->and($log->subject_id)->toBe($order->id)
        ->and($log->before)->toBe(['status' => 'PENDING_CONFIRMATION'])
        ->and($log->after)->toBe(['status' => 'CONFIRMED'])
        ->and($log->actor_id)->toBe($staff->id)
        ->and($log->ip)->toBe('127.0.0.1');

    auditPanel('owner');
    $this->getJson(route('admin.audit-logs.index'))
        ->assertOk()
        ->assertJsonPath('data.0.type', 'order')
        ->assertJsonPath('data.0.action', 'order.confirm')
        ->assertJsonPath('data.0.actor', ['id' => $staff->id, 'name' => 'سارة'])
        ->assertJsonPath('data.0.before.status', 'PENDING_CONFIRMATION')
        ->assertJsonPath('data.0.after.status', 'CONFIRMED')
        ->assertJsonPath('data.0.ip', '127.0.0.1')
        ->assertJsonPath('meta.total', 1);
});

it('logs a retail price change as type price, and other fields of the same request as product', function () {
    auditPanel('owner');
    $product = Product::factory()->create();
    $variant = $product->variants()->create(['combination_key' => 'default', 'retail_price' => '100.00', 'is_available' => true]);

    $this->putJson(route('admin.products.variants', $product), ['variants' => [
        ['id' => $variant->id, 'retail_price' => '120.00', 'is_available' => false],
    ]])->assertOk();

    $price = AuditLog::query()->where('type', 'price')->sole();
    $other = AuditLog::query()->where('type', 'product')->sole();

    expect($price->action)->toBe('price.updated')
        ->and($price->subject_type)->toBe('variant')
        ->and($price->subject_id)->toBe($variant->id)
        ->and($price->before)->toBe(['retail_price' => '100.00'])
        ->and($price->after)->toBe(['retail_price' => '120.00'])
        ->and($other->action)->toBe('variant.updated')
        ->and($other->before)->toBe(['is_available' => true])
        ->and($other->after)->toBe(['is_available' => false]);
});

it('leaves no row when the action fails or rolls back', function () {
    auditPanel('staff');
    $order = Order::factory()->create(['status' => OrderStatus::Delivered]);

    $this->postJson(route('admin.orders.confirm', $order))->assertConflict();

    try {
        DB::transaction(function (): void {
            app(CouponService::class)->create(['code' => 'ROLLBACK', 'pct' => '10']);

            throw new RuntimeException('after the coupon');
        });
    } catch (RuntimeException) {
    }

    expect(AuditLog::query()->count())->toBe(0);
});

it('does not log the customer cancelling their own order', function () {
    $customer = User::factory()->customer()->create();
    $order = Order::factory()->for($customer)->create(['status' => OrderStatus::PendingConfirmation]);

    $this->withToken($customer->createToken('store', ['store'])->plainTextToken)
        ->postJson("/api/v1/orders/{$order->number}/cancel", ['reason' => 'غيرت رأيي'])
        ->assertOk();

    expect(AuditLog::query()->count())->toBe(0);
});

it('is for the owner only: staff get 403', function () {
    auditPanel('staff');

    $this->getJson(route('admin.audit-logs.index'))->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
});

it('filters by actor, type and Damascus dates, newest first', function () {
    $owner = auditPanel('owner');
    $staff = User::factory()->staff()->create();

    // 22:30 UTC on 1 March is 2 March in Damascus; 20:00 UTC is still 1 March there.
    $late = AuditLog::factory()->create(['actor_id' => $staff->id, 'type' => 'price', 'created_at' => '2026-03-01 22:30:00']);
    $early = AuditLog::factory()->create(['actor_id' => $staff->id, 'type' => 'product', 'created_at' => '2026-03-01 20:00:00']);
    $mine = AuditLog::factory()->create(['actor_id' => $owner->id, 'type' => 'price', 'created_at' => '2026-03-02 10:00:00']);

    $ids = fn (array $query) => array_column($this->getJson(route('admin.audit-logs.index', $query))->assertOk()->json('data'), 'id');

    expect($ids([]))->toBe([$mine->id, $early->id, $late->id])
        ->and($ids(['actor' => $staff->id]))->toBe([$early->id, $late->id])
        ->and($ids(['type' => 'price']))->toBe([$mine->id, $late->id])
        ->and($ids(['from' => '2026-03-02', 'to' => '2026-03-02']))->toBe([$mine->id, $late->id])
        ->and($ids(['to' => '2026-03-01']))->toBe([$early->id]);

    $this->getJson(route('admin.audit-logs.index', ['type' => 'payments']))->assertUnprocessable()->assertJsonValidationErrors('type', 'details');
    $this->getJson(route('admin.audit-logs.index', ['from' => '2026-03-02', 'to' => '2026-03-01']))->assertUnprocessable()->assertJsonValidationErrors('to', 'details');
});

it('never updates or deletes a row', function () {
    $log = AuditLog::factory()->create();

    expect(fn () => $log->update(['action' => 'changed']))->toThrow(LogicException::class)
        ->and(fn () => $log->delete())->toThrow(LogicException::class)
        ->and($log->fresh()->action)->toBe('product.updated');
});

it('never logs passwords or tokens', function () {
    auditPanel('owner');
    $this->postJson(route('admin.staff.store'), ['name' => 'سارة', 'email' => 'sara@example.com'])->assertCreated();
    $staff = User::query()->where('email', 'sara@example.com')->sole();
    $staff->forceFill(['password' => 'secret-password-1'])->save();

    $this->postJson(route('admin.staff.disable', $staff->id))->assertOk();
    $this->postJson(route('admin.staff.enable', $staff->id))->assertOk();
    $row = app(AuditLogger::class)->log(AuditType::Staff, 'staff.test', 'staff', ['password' => 'a', 'name' => 'x'], ['remember_token' => 'b', 'api_secret' => 'c', 'name' => 'y'], $staff->id);

    $logs = AuditLog::query()->orderBy('id')->get();
    expect($logs->pluck('action')->all())->toBe(['staff.invited', 'staff.disabled', 'staff.enabled', 'staff.test'])
        ->and($logs->first()->after)->toBe(['name' => 'سارة', 'email' => 'sara@example.com'])
        ->and($row->before)->toBe(['name' => 'x'])
        ->and($row->after)->toBe(['name' => 'y']);

    foreach ($logs as $log) {
        expect(json_encode([$log->before, $log->after]))->not->toContain('password')->not->toContain('token')->not->toContain('secret');
    }
});

it('logs a new sort order with the ids before and after', function () {
    auditPanel('staff');
    $first = Brand::factory()->create(['sort' => 0]);
    $second = Brand::factory()->create(['sort' => 1]);

    $this->putJson(route('admin.brands.sort'), ['ids' => [$second->id, $first->id]])->assertNoContent();
    $this->putJson(route('admin.brands.sort'), ['ids' => [$second->id, $first->id]])->assertNoContent();

    $log = AuditLog::query()->sole();
    expect($log->type)->toBe(AuditType::Catalog)
        ->and($log->action)->toBe('brand.sorted')
        ->and($log->before)->toBe(['ids' => [$first->id, $second->id]])
        ->and($log->after)->toBe(['ids' => [$second->id, $first->id]]);
});

it('logs every type with its action', function (string $type, string $action) {
    $owner = auditPanel('owner');

    match ($type) {
        'order' => $this->postJson(route('admin.orders.notes.store', Order::factory()->create()), ['body' => 'اتصلت بالزبون'])->assertCreated(),
        'product' => $this->patchJson(route('admin.products.visibility', Product::factory()->create(['is_visible' => false])), ['is_visible' => true])->assertOk(),
        'price' => $this->putJson(route('admin.products.variants', $product = Product::factory()->create()), ['variants' => [
            ['id' => $product->variants()->create(['combination_key' => 'default', 'retail_price' => null])->id, 'retail_price' => '50.00'],
        ]])->assertOk(),
        'trader' => $this->postJson(route('admin.traders.approve', TraderProfile::factory()->status(TraderStatus::Pending)->create()->user_id))->assertOk(),
        'customer' => $this->postJson(route('admin.customers.block', User::factory()->customer()->create()->id), ['reason' => 'احتيال'])->assertOk(),
        'coupon' => $this->postJson(route('admin.coupons.store'), ['code' => 'NEW1', 'pct' => '10'])->assertCreated(),
        'settings' => $this->putJson(route('admin.settings.store.update'), ['name_ar' => 'متجر التدقيق'])->assertOk(),
        'catalog' => $this->postJson(route('admin.brands.store'), ['name_ar' => 'سامسونج'])->assertCreated(),
        'content' => $this->putJson(route('admin.pages.update', 'about'), ['title_ar' => 'من نحن', 'content_ar' => '<p>متجرنا</p>'])->assertOk(),
        'staff' => $this->postJson(route('admin.staff.store'), ['name' => 'سارة', 'email' => 'sara@example.com'])->assertCreated(),
        'location' => $this->patchJson(route('admin.governorates.update', Governorate::factory()->create()), ['delivery_enabled' => false])->assertOk(),
    };

    $log = AuditLog::query()->latest('id')->first();
    expect($log?->type->value)->toBe($type)
        ->and($log->action)->toBe($action)
        ->and($log->actor_id)->toBe($owner->id);
})->with([
    ['order', 'order.note_added'],
    ['product', 'product.visibility_changed'],
    ['price', 'price.updated'],
    ['trader', 'trader.approved'],
    ['customer', 'customer.blocked'],
    ['coupon', 'coupon.created'],
    ['settings', 'settings.store_updated'],
    ['catalog', 'brand.created'],
    ['content', 'page.updated'],
    ['staff', 'staff.invited'],
    ['location', 'governorate.updated'],
]);

it('logs the wholesale fields of a category as price and its other fields as catalog', function () {
    auditPanel('owner');
    $category = Category::factory()->create(['name_ar' => 'هواتف', 'wholesale_discount_pct' => null]);

    $this->patchJson(route('admin.categories.update', $category), ['name_ar' => 'جوالات', 'wholesale_discount_pct' => '5.00'])->assertOk();

    expect(AuditLog::query()->orderBy('id')->get(['type', 'action', 'after'])->map->only(['type', 'action', 'after'])->all())->toBe([
        ['type' => AuditType::Price, 'action' => 'price.category_updated', 'after' => ['wholesale_discount_pct' => '5.00']],
        ['type' => AuditType::Catalog, 'action' => 'category.updated', 'after' => ['name_ar' => 'جوالات']],
    ]);
});

it('logs a product from creation to deletion, without the derived columns', function () {
    auditPanel('owner');
    $category = Category::factory()->create();
    $color = OptionType::factory()->create();
    $black = OptionValue::factory()->for($color)->create();

    $id = $this->postJson(route('admin.products.store'), ['category_id' => $category->id, 'name_ar' => 'آيفون 15'])->assertCreated()->json('data.id');
    $product = Product::query()->findOrFail($id);
    $this->putJson(route('admin.products.options', $product), ['option_types' => [['option_type_id' => $color->id, 'value_ids' => [$black->id]]], 'confirm' => true])->assertOk();
    $this->patchJson(route('admin.products.update', $product), ['name_ar' => 'آيفون 16'])->assertOk();
    $copyId = $this->postJson(route('admin.products.duplicate', $product))->assertCreated()->json('data.id');
    $this->deleteJson(route('admin.products.destroy', $copyId))->assertNoContent();

    $logs = AuditLog::query()->orderBy('id')->get();
    expect($logs->pluck('action')->all())->toBe(['product.created', 'product.options_updated', 'product.updated', 'product.duplicated', 'product.deleted'])
        ->and($logs[0]->after)->toMatchArray(['name_ar' => 'آيفون 15', 'category_id' => $category->id, 'is_visible' => false])
        ->and($logs[0]->after)->not->toHaveKeys(['search_text', 'display_retail_price', 'is_publishable'])
        ->and($logs[1]->after)->toEqual(['option_type_ids' => [$color->id], 'variant_keys' => [(string) $black->id]])
        ->and($logs[2]->before)->toBe(['name_ar' => 'آيفون 15'])
        ->and($logs[2]->after)->toBe(['name_ar' => 'آيفون 16'])
        ->and($logs[3]->subject_id)->toBe($copyId)
        ->and($logs[3]->after['source_id'])->toBe($product->id)
        ->and($logs[4]->subject_id)->toBe($copyId)
        ->and($logs[4]->before['name_ar'])->toBe('آيفون 16 (نسخة)');
});

describe('names, kinds and the export (REQ13)', function () {
    it('shows the current name, the saved one after a delete, and the browser', function () {
        auditPanel('owner');
        $id = $this->withHeader('User-Agent', 'Firefox on Windows')->postJson(route('admin.brands.store'), ['name_ar' => 'تتن'])->assertCreated()->json('data.id');
        $this->patchJson(route('admin.brands.update', $id), ['name_ar' => 'تيتان'])->assertOk();

        $this->getJson(route('admin.audit-logs.index'))
            ->assertJsonPath('data.1.action', 'brand.created')->assertJsonPath('data.1.kind', 'create')
            ->assertJsonPath('data.1.subject_label', 'تيتان')->assertJsonPath('data.1.subject_deleted', false)
            ->assertJsonPath('data.1.user_agent', 'Firefox on Windows');

        $this->deleteJson(route('admin.brands.destroy', $id))->assertNoContent();
        $this->getJson(route('admin.audit-logs.index'))
            ->assertJsonPath('data.*.subject_label', ['تيتان', 'تيتان', 'تتن'])
            ->assertJsonPath('data.*.subject_deleted', [true, true, true]);

        // Either name finds every row of the brand.
        $this->getJson(route('admin.audit-logs.index', ['q' => 'تتن']))->assertJsonPath('meta.total', 3);
        $this->getJson(route('admin.audit-logs.index', ['q' => '%']))->assertJsonPath('meta.total', 0);
        $this->getJson(route('admin.audit-logs.index', ['kind' => 'remove']))->assertJsonPath('meta.total', 1);
        $this->getJson(route('admin.audit-logs.index', ['kind' => 'x']))->assertUnprocessable();
    });

    it('names the group a sort was in, not the item with the same id', function () {
        auditPanel('owner');
        $type = OptionType::factory()->create(['name_ar' => 'السعة']);
        $values = OptionValue::factory()->count(2)->for($type)->create();
        $this->putJson(route('admin.option-types.values.sort', $type), ['ids' => $values->reverse()->pluck('id')->values()->all()])->assertNoContent();

        $this->getJson(route('admin.audit-logs.index'))->assertJsonPath('data.0.subject_label', 'السعة')->assertJsonPath('data.0.subject_deleted', false);
    });

    it('gives a kind to every action the panel logs', function () {
        $actions = collect(File::allFiles(app_path()))
            ->flatMap(fn ($file) => preg_match_all("/(?:audit->log\\w*\\(AuditType::\\w+, [^']*|this->save\\(SettingsService::\\w+, |\\? |: |=> )'([a-z_]+\\.[a-z_]+)'/", $file->getContents(), $found) ? $found[1] : [])
            ->filter(fn (string $action) => preg_match('/^(order\\.(advance|cancel|confirm|reject_receipt|revert|fraud_removed|note_added)|(product|product_image|variant|price|category|brand|option_type|option_value|coupon|banner|testimonial|page|governorate|district|customer|product_request|staff|account|settings)\\.[a-z_]+)$/', $action) === 1)
            ->reject(fn (string $name) => in_array($name, ['product.images', 'category.parent', 'staff.current_password_wrong', 'staff.cannot_disable_owner'], true))
            ->merge(['trader.approved', 'trader.reactivated', 'trader.converted', 'trader.rejected', 'trader.suspended'])
            ->merge(array_map(fn (string $subject) => "{$subject}.sorted", ['brand', 'category', 'option_type', 'option_value', 'product_image', 'banner', 'testimonial', 'district']))
            ->unique();

        expect($actions->count())->toBeGreaterThan(60)
            ->and($actions->reject(fn (string $action) => AuditKind::of($action) !== null)->values()->all())->toBe([]);
    });

    it('loads up to 50 rows with a fixed number of queries', function () {
        auditPanel('owner');
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson(route('admin.audit-logs.index', ['per_page' => 80]))->assertOk()->assertJsonPath('meta.per_page', 50);

            return count(DB::getQueryLog());
        };
        $row = fn () => AuditLog::factory()->create(['subject_type' => 'brand', 'subject_id' => Brand::factory()->create()->id]);
        $row();
        $count(); // The token is checked on the first request only.
        $one = $count();
        $row();
        $row();

        expect($count())->toBe($one);
    });

    it('exports every matching row as CSV that Excel reads and cannot run', function () {
        $this->travelTo('2026-12-16 10:00:00');
        $owner = auditPanel('owner');
        Brand::factory()->create(['id' => 7, 'name_ar' => '=HYPERLINK("http://evil")']);
        AuditLog::factory()->count(501)->create(['action' => 'brand.updated', 'type' => 'catalog', 'subject_type' => 'brand', 'subject_id' => 7, 'actor_id' => $owner->id, 'before' => ['is_visible' => false], 'after' => ['is_visible' => true]]);
        AuditLog::factory()->create(['action' => 'order.confirm', 'type' => 'order', 'subject_type' => 'order']);

        $response = $this->get(route('admin.audit-logs.export', ['type' => 'catalog']))->assertOk();
        $csv = $response->streamedContent();
        $lines = explode("\n", trim($csv));

        expect($response->headers->get('Content-Type'))->toContain('text/csv')
            ->and($response->headers->get('Content-Disposition'))->toContain('audit-log-2026-12-16.csv')
            ->and(str_starts_with($csv, "\xEF\xBB\xBF"))->toBeTrue()
            ->and($lines)->toHaveCount(502)
            ->and(str_getcsv($lines[1], escape: ''))->toBe(['2026-12-16 13:00:00', 'المالك', 'تعديل', 'brand.updated', 'brand', "'=HYPERLINK(\"http://evil\")", 'is_visible: false ← true', AuditLog::query()->where('type', 'catalog')->latest('id')->value('ip')]);
    });
});

describe('access.denied (REQ14)', function () {
    it('logs a staff account refused by a route ability once in ten minutes, without the body', function () {
        $staff = auditPanel('staff');

        $this->getJson(route('admin.audit-logs.index').'?q=secret')->assertForbidden();
        $this->getJson(route('admin.audit-logs.index'))->assertForbidden();

        $log = AuditLog::query()->where('action', 'access.denied')->sole();
        expect($log->actor_id)->toBe($staff->id)
            ->and($log->type)->toBe(AuditType::Staff)
            ->and([$log->subject_type, $log->subject_id])->toBe(['staff', $staff->id])
            ->and($log->after)->toEqual(['ability' => 'audit.view', 'route' => 'admin.audit-logs.index'])
            ->and($log->ip)->not->toBeNull()
            ->and(AuditKind::of('access.denied'))->toBe(AuditKind::Access);

        $this->travel(11)->minutes();
        $this->getJson(route('admin.audit-logs.index'))->assertForbidden();
        expect(AuditLog::query()->where('action', 'access.denied')->count())->toBe(2);
    });

    it('logs a refused request with only the route name when a form request refuses it', function () {
        auditPanel('staff');
        $product = Product::factory()->create();

        $this->patchJson(route('admin.products.update', $product), ['wholesale_excluded' => true])->assertForbidden();

        expect(AuditLog::query()->where('action', 'access.denied')->sole()->after)->toBe(['route' => 'admin.products.update']);
    });

    it('lets the panel report its owner only page, shared with the route refusal', function () {
        auditPanel('staff');

        $this->postJson(route('admin.audit-logs.access-denied'), ['ability' => 'settings.manage', 'path' => '/admin/settings'])->assertNoContent();
        $this->getJson(route('admin.settings.store'))->assertForbidden();

        expect(AuditLog::query()->where('action', 'access.denied')->sole()->after)->toEqual(['ability' => 'settings.manage', 'path' => '/admin/settings']);

        $this->postJson(route('admin.audit-logs.access-denied'), ['ability' => 'orders.manage'])->assertNoContent();
        $this->postJson(route('admin.audit-logs.access-denied'), ['ability' => 'nope'])->assertUnprocessable()->assertJsonValidationErrors('ability', 'details');
        expect(AuditLog::query()->where('action', 'access.denied')->count())->toBe(1);
    });

    it('writes nothing for the owner, who has every ability', function () {
        auditPanel();

        $this->postJson(route('admin.audit-logs.access-denied'), ['ability' => 'audit.view'])->assertNoContent();

        expect(AuditLog::query()->where('action', 'access.denied')->exists())->toBeFalse();
    });
});
