<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Media\UploadRequest;
use App\Http\Resources\Admin\UploadedFileResource;
use App\Services\Media\UploadService;
use Illuminate\Http\JsonResponse;

class UploadController extends Controller
{
    public function __construct(private readonly UploadService $uploads) {}

    public function store(UploadRequest $request): JsonResponse
    {
        $result = $this->uploads->store($request->file('file'), $request->validated('purpose'));

        return UploadedFileResource::make($result)->response()->setStatusCode(201);
    }
}
