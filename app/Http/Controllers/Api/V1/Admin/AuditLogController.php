<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Audit\AuditLogIndexRequest;
use App\Http\Resources\Admin\AuditLogResource;
use App\Http\Resources\Concerns\PaginatesResponse;
use App\Services\AuditLogExport;
use App\Services\AuditLogger;
use App\Services\AuditSubjects;
use App\Support\PerPage;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The audit log, read only, newest first. audit.view (the owner).
 */
class AuditLogController extends Controller
{
    use PaginatesResponse;

    public function __construct(private readonly AuditLogger $audit, private readonly AuditSubjects $subjects) {}

    public function index(AuditLogIndexRequest $request): JsonResponse
    {
        $page = $this->audit->listQuery($request->filters())->paginate(PerPage::resolve($request, PerPage::AUDIT_MAX, PerPage::ADMIN_DEFAULT));
        $this->subjects->attach($page->getCollection());

        return $this->paginated($page, AuditLogResource::class);
    }

    /**
     * Every row of the same filters, as a CSV file.
     */
    public function export(AuditLogIndexRequest $request, AuditLogExport $export): StreamedResponse
    {
        $filters = $request->filters();

        return response()->streamDownload(
            fn () => $export->write($filters),
            'audit-log-'.now(AuditLogger::TIMEZONE)->format('Y-m-d').'.csv',
            ['Content-Type' => 'text/csv; charset=UTF-8'],
        );
    }
}
