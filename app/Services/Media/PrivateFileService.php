<?php

namespace App\Services\Media;

use App\Models\PaymentReceipt;
use App\Models\ProductRequest;
use App\Models\TraderProfile;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Private files (payment receipts, commercial register images, pictures of product requests) live on the unpublished `local`
 * disk and are served only through a signed link valid for five minutes. The tasks that own a
 * file (T20, T21, T22) decide who may get its link and hand out temporaryUrl().
 */
class PrivateFileService
{
    public const TTL_MINUTES = 5;

    public const TYPE_RECEIPT = 'receipt';

    public const TYPE_TRADER_DOC = 'trader-doc';

    public const TYPE_PRODUCT_REQUEST = 'product-request';

    public const TYPES = [self::TYPE_RECEIPT, self::TYPE_TRADER_DOC, self::TYPE_PRODUCT_REQUEST];

    /** Payment receipts: JPG, PNG or WebP up to 5 MB (as the contract says). */
    public const RECEIPT_TYPES = ['jpg', 'jpeg', 'png', 'webp'];

    public const RECEIPT_MAX_KB = 5 * 1024;

    private const PRODUCT_REQUEST_WIDTH = 1600;

    public function __construct(private readonly ImageProcessor $processor) {}

    /**
     * Stores a payment receipt on the private disk as receipts/{user_id}/{uuid}.{ext}.
     */
    public function storeReceipt(User $user, UploadedFile $file): string
    {
        $extension = $file->guessExtension() ?? $file->getClientOriginalExtension();

        return $file->storeAs("receipts/{$user->id}", Str::uuid().'.'.$extension, ['disk' => 'local']);
    }

    /**
     * Stores the picture of a product request as product-requests/{user_id}/{uuid}.webp: re-encoded,
     * so the place where it was taken does not stay in it (REQ20).
     */
    public function storeProductRequestImage(User $user, UploadedFile $file): string
    {
        $path = "product-requests/{$user->id}/".Str::uuid().'.webp';
        $image = $this->processor->toWebp($file->getRealPath(), ['image' => self::PRODUCT_REQUEST_WIDTH])['image'];
        Storage::disk('local')->put($path, $image['contents']);

        return $path;
    }

    public function delete(?string $path): void
    {
        if ($path !== null) {
            Storage::disk('local')->delete($path);
        }
    }

    /**
     * The link starts with APP_URL, never with the address the request came on: the storefront server
     * calls the API on an address no browser can open (REQ23). So only the path is signed, and the
     * route checks it with signed:relative.
     *
     * @return array{url: string, expires_at: string}
     */
    public function temporaryUrl(string $type, int $id): array
    {
        $expiresAt = now()->addMinutes(self::TTL_MINUTES);

        return [
            'url' => rtrim((string) config('app.url'), '/').URL::temporarySignedRoute('files.show', $expiresAt, ['type' => $type, 'id' => $id], absolute: false),
            'expires_at' => $expiresAt->toIso8601ZuluString(),
        ];
    }

    /**
     * The file's path on the local disk, or 404 when the record or its file is gone.
     */
    public function pathFor(string $type, int $id): string
    {
        $path = match ($type) {
            self::TYPE_RECEIPT => PaymentReceipt::query()->whereKey($id)->value('path'),
            self::TYPE_TRADER_DOC => TraderProfile::query()->whereKey($id)->value('cr_image_path'),
            self::TYPE_PRODUCT_REQUEST => ProductRequest::query()->whereKey($id)->value('image_path'),
            default => null,
        };

        if ($path === null || ! Storage::disk('local')->exists($path)) {
            throw new NotFoundHttpException;
        }

        return $path;
    }
}
