<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Banner;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Coupon;
use App\Models\OptionType;
use App\Models\OptionValue;
use App\Models\Order;
use App\Models\Page;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\User;
use App\Models\Variant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Smartlife\Locations\Models\District;
use Smartlife\Locations\Models\Governorate;

/**
 * The names of audited items (REQ13): saved on the row when it is written, and looked up again when
 * the log is read, so a renamed item shows its current name and a deleted one its saved name.
 */
class AuditSubjects
{
    /** @var array<string, class-string<Model>> */
    private const MODELS = [
        'order' => Order::class,
        'product' => Product::class,
        'variant' => Variant::class,
        'product_image' => ProductImage::class,
        'category' => Category::class,
        'brand' => Brand::class,
        'option_type' => OptionType::class,
        'option_value' => OptionValue::class,
        'coupon' => Coupon::class,
        'page' => Page::class,
        'banner' => Banner::class,
        'governorate' => Governorate::class,
        'district' => District::class,
        'user' => User::class,
        'staff' => User::class,
        'trader' => User::class,
    ];

    /** A sort is logged with the id of the group it sorted: the parent, not one of the items. */
    private const SORTED_GROUPS = [
        'option_value' => 'option_type',
        'product_image' => 'product',
        'district' => 'governorate',
    ];

    /** The relations a name needs. */
    private const WITH = [Variant::class => ['product', 'values'], ProductImage::class => ['product']];

    /**
     * The name to save with a new row: the model's, or the stored item's, or the one in the values
     * logged (an item deleted just before).
     *
     * @param  array<string, mixed>|null  $values
     */
    public function labelFor(Model|string $subject, ?int $id, string $action, ?array $values): ?string
    {
        $model = $subject instanceof Model ? $subject : $this->find(self::typeOf($subject, $action), $id);
        $label = $model === null ? null : $this->name($model);

        return Str::limit((string) ($label ?? $values['name_ar'] ?? $values['name'] ?? ''), 250) ?: null;
    }

    /**
     * Sets current_label and subject_deleted on rows about to be shown, with one query per type.
     *
     * @param  Collection<int, AuditLog>  $logs
     */
    public function attach(Collection $logs): void
    {
        $known = $logs->filter(fn (AuditLog $log) => $log->subject_id !== null && isset(self::MODELS[self::typeOf($log->subject_type, $log->action)]));
        $found = $known->groupBy(fn (AuditLog $log) => self::MODELS[self::typeOf($log->subject_type, $log->action)])
            ->map(fn (Collection $group, string $class) => $class::query()->with(self::WITH[$class] ?? [])->findMany($group->pluck('subject_id')->unique())->keyBy->getKey());

        foreach ($logs as $log) {
            $class = self::MODELS[self::typeOf($log->subject_type, $log->action)] ?? null;
            $model = $class === null || $log->subject_id === null ? null : $found[$class]->get($log->subject_id);
            $log->currentLabel = $model === null ? null : $this->name($model);
            $log->subjectDeleted = $class !== null && $log->subject_id !== null && $model === null;
        }
    }

    private static function typeOf(string $subjectType, string $action): string
    {
        return str_ends_with($action, '.sorted') ? (self::SORTED_GROUPS[$subjectType] ?? $subjectType) : $subjectType;
    }

    private function find(string $type, ?int $id): ?Model
    {
        $class = self::MODELS[$type] ?? null;

        return $class === null || $id === null ? null : $class::query()->with(self::WITH[$class] ?? [])->find($id);
    }

    private function name(Model $model): ?string
    {
        $name = match (true) {
            $model instanceof Order => $model->number,
            $model instanceof Coupon => $model->code,
            $model instanceof User => $model->name,
            $model instanceof Page => $model->title_ar,
            $model instanceof OptionValue => $model->label_ar,
            $model instanceof Banner => $model->alt_ar,
            $model instanceof ProductImage => $model->product?->name_ar,
            $model instanceof Variant => implode(' - ', array_filter([$model->product?->name_ar, $model->values->pluck('label_ar')->implode(' / ')])),
            default => $model->getAttribute('name_ar'),
        };

        return filled($name) ? (string) $name : null;
    }
}
