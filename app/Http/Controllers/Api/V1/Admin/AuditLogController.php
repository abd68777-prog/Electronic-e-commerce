<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Audit\AuditLogIndexRequest;
use App\Http\Resources\Admin\AuditLogResource;
use App\Http\Resources\Concerns\PaginatesResponse;
use App\Services\AuditLogger;
use App\Support\PerPage;
use Illuminate\Http\JsonResponse;

/**
 * The audit log, read only, newest first. audit.view (the owner).
 */
class AuditLogController extends Controller
{
    use PaginatesResponse;

    public function __construct(private readonly AuditLogger $audit) {}

    public function index(AuditLogIndexRequest $request): JsonResponse
    {
        return $this->paginated($this->audit->listQuery($request->filters()), AuditLogResource::class, PerPage::ADMIN_MAX, PerPage::ADMIN_DEFAULT);
    }
}
