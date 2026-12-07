<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Media\PrivateFileService;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Serves a private file behind a temporary signed link (see PrivateFileService::temporaryUrl).
 */
class FileController extends Controller
{
    public function __construct(private readonly PrivateFileService $files) {}

    public function show(string $type, int $id): StreamedResponse
    {
        return Storage::disk('local')->response($this->files->pathFor($type, $id), headers: [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
