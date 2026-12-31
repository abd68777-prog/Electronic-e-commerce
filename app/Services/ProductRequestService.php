<?php

namespace App\Services;

use App\Enums\AuditType;
use App\Enums\ProductRequestStatus;
use App\Events\ProductRequested;
use App\Exceptions\ApiException;
use App\Models\ProductRequest;
use App\Models\User;
use App\Services\Media\PrivateFileService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Products customers ask for that the store does not have (REQ20): a customer sends a picture or a
 * description, and the staff read it in the panel and contact them.
 */
class ProductRequestService
{
    /** The most requests one account sends in any 24 hours; refused ones do not count. */
    public const DAILY_LIMIT = 5;

    public function __construct(
        private readonly PrivateFileService $files,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * The account's row stays locked, so requests sent together cannot pass the limit.
     *
     * @param  array{description?: string|null, phone?: string|null}  $data  Validated CreateProductRequest data
     */
    public function create(User $user, array $data, ?UploadedFile $image): ProductRequest
    {
        $path = null;

        try {
            return DB::transaction(function () use ($user, $data, $image, &$path): ProductRequest {
                User::query()->whereKey($user->id)->lockForUpdate()->first();
                $this->ensureBelowLimit($user);

                if (filled($data['phone'] ?? null)) {
                    $user->update(['phone' => $data['phone']]);
                }

                $path = $image === null ? null : $this->files->storeProductRequestImage($user, $image);
                $productRequest = ProductRequest::query()->create([
                    'user_id' => $user->id,
                    'description' => $data['description'] ?? null,
                    'image_path' => $path,
                    'status' => ProductRequestStatus::New,
                ]);
                ProductRequested::dispatch($productRequest);

                return $productRequest;
            });
        } catch (Throwable $e) {
            $this->files->delete($path);

            throw $e;
        }
    }

    /**
     * Newest first.
     *
     * @return Builder<ProductRequest>
     */
    public function listQuery(?ProductRequestStatus $status, ?string $q): Builder
    {
        return $this->matching($q)
            ->with('user:id,name,phone')
            ->when($status !== null, fn (Builder $query) => $query->where('status', $status))
            ->orderByDesc('id');
    }

    /**
     * How many requests of each status match the same search: the counts on the list's tabs.
     *
     * @return array<string, int>
     */
    public function statusCounts(?string $q): array
    {
        $counts = $this->matching($q)->toBase()
            ->selectRaw('status, COUNT(*) as requests')
            ->groupBy('status')
            ->pluck('requests', 'status');

        return collect(ProductRequestStatus::cases())
            ->mapWithKeys(fn (ProductRequestStatus $status) => [$status->value => (int) ($counts[$status->value] ?? 0)])
            ->all();
    }

    public function updateStatus(ProductRequest $productRequest, ProductRequestStatus $status): ProductRequest
    {
        DB::transaction(function () use ($productRequest, $status): void {
            $productRequest->update(['status' => $status]);
            $this->audit->logChanges(AuditType::Customer, 'product_request.updated', $productRequest);
        });

        return $productRequest;
    }

    public function delete(ProductRequest $productRequest): void
    {
        DB::transaction(function () use ($productRequest): void {
            $productRequest->delete();
            $this->audit->logDeleted(AuditType::Customer, 'product_request.deleted', $productRequest, ['image_path']);
        });

        $this->files->delete($productRequest->image_path);
    }

    /**
     * 429 with the seconds until the oldest of the last five requests is a day old.
     */
    private function ensureBelowLimit(User $user): void
    {
        $oldest = ProductRequest::query()
            ->where('user_id', $user->id)
            ->where('created_at', '>', now()->subDay())
            ->orderByDesc('id')
            ->skip(self::DAILY_LIMIT - 1)
            ->first();

        if ($oldest !== null) {
            $retryAfter = max(1, (int) ceil(now()->diffInSeconds($oldest->created_at->addDay())));

            throw ApiException::make('TOO_MANY_REQUESTS', 429, ['retry_after' => $retryAfter], ['Retry-After' => $retryAfter]);
        }
    }

    /**
     * The customer's name or phone, or the description.
     *
     * @return Builder<ProductRequest>
     */
    private function matching(?string $q): Builder
    {
        return ProductRequest::query()->when(filled($q), function (Builder $query) use ($q): void {
            $like = '%'.addcslashes(trim($q), '%_\\').'%';

            $query->where(fn (Builder $match) => $match
                ->where('description', 'like', $like)
                ->orWhereHas('user', fn (Builder $user) => $user->where(function (Builder $person) use ($like, $q): void {
                    $person->where('name', 'like', $like);
                    CustomerService::orWherePhoneMatches($person, trim($q));
                })));
        });
    }
}
