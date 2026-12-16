<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\PermissionName;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\ExportService;
use App\Services\ReportService;
use App\Support\ApiResponse;
use App\Support\Csv;
use App\Support\Export\Document;
use App\Support\Export\Section;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class ReportController extends Controller
{
    public function __construct(private readonly ReportService $reports) {}

    public function index(Request $request): JsonResponse
    {
        return ApiResponse::success([
            'reports' => $this->reports->available($request->user()),
            'can_export' => $request->user()->can(PermissionName::ReportsExport->value),
        ]);
    }

    public function show(Request $request, string $report): JsonResponse
    {
        [$definition, $filters] = $this->prepare($request, $report);

        // Newest first on screen.
        $page = $definition['query']->orderByDesc($definition['query']->getModel()->getQualifiedKeyName())
            ->paginate((int) ($filters['per_page'] ?? 25));

        $response = ApiResponse::page($page, fn ($record) => $definition['row']($record) + [
            'link' => $this->reports->link($request->user(), $report, $record),
        ]);
        $body = $response->getData(true);
        $body['columns'] = collect($definition['columns'])
            ->map(fn (string $label, string $key) => ['key' => $key, 'label' => $label])->values();

        return $response->setData($body);
    }

    public function export(Request $request, string $report, AuditLogger $audit, ExportService $exports): Response
    {
        $this->permit(PermissionName::ReportsExport);
        [$definition, $filters] = $this->prepare($request, $report);
        $format = $request->validate(['format' => ['nullable', Rule::in(['csv', ...ExportService::FORMATS])]])['format'] ?? 'csv';

        if ($format === 'pdf') {
            $exports->ensureFitsPdf((clone $definition['query'])->count());
        }

        $audit->record('report.exported', new: ['report' => $report, 'format' => $format, 'filters' => $filters]);

        if ($format === 'csv') {
            return Csv::download(
                "{$report}-".now(config('app.org_timezone'))->format('Y-m-d').'.csv',
                $definition['columns'], $definition['query'], $definition['row'],
            );
        }

        // Read in chunks, and only as the file is written.
        $rows = (function () use ($definition) {
            foreach ($definition['query']->lazyById(500) as $record) {
                yield ($definition['row'])($record);
            }
        })();
        $document = new Document(
            $this->reports->title($report),
            [Section::table('', $definition['columns'], $rows)],
            $request->user()->name,
            $this->reports->describe($filters),
        );

        return $exports->download($document, $format, $report);
    }

    public function auditLogs(Request $request): JsonResponse
    {
        $this->permit(PermissionName::AuditView);
        $filters = $request->validate([
            'action' => ['nullable', 'string', 'max:100'],
            'user' => ['nullable', 'string', 'max:255'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $definition = $this->reports->build($request->user(), 'audit', $filters);
        $page = $definition['query']
            ->when($filters['action'] ?? null, fn ($q, $v) => $q->where('action', $v))
            ->when($filters['user'] ?? null, fn ($q, $v) => $q->whereIn('user_id',
                User::where('email', 'like', '%'.addcslashes($v, '%_\\').'%')->select('id')))
            ->orderByDesc('id')->paginate(30);

        return ApiResponse::page($page, fn (AuditLog $l) => [
            'id' => $l->id,
            'action' => $l->action,
            'user' => $l->user ? ($l->user->email ?? $l->user->name) : null,
            'record' => $l->auditable_type ? class_basename($l->auditable_type)." {$l->auditable_id}" : null,
            'old_values' => $l->old_values,
            'new_values' => $l->new_values,
            'ip_address' => $l->ip_address,
            'user_agent' => $l->user_agent,
            'created_at' => $l->created_at->toIso8601String(),
        ]);
    }

    public function auditActions(): JsonResponse
    {
        $this->permit(PermissionName::AuditView);

        return ApiResponse::success(AuditLog::query()->distinct()->orderBy('action')->pluck('action'));
    }

    /** @return array{0: array, 1: array} */
    private function prepare(Request $request, string $report): array
    {
        abort_unless($this->reports->exists($report), 404);
        abort_unless($this->reports->permits($request->user(), $report), 403);

        $filters = $request->validate([
            'department_id' => ['nullable', 'integer'],
            'status' => ['nullable', Rule::in($this->reports->statuses($report))],
            'year' => ['nullable', 'integer', 'between:2000,2100'],
            'cycle_id' => ['nullable', 'integer'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return [$this->reports->build($request->user(), $report, $filters), $filters];
    }
}
