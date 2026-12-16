<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\PermissionName;
use App\Enums\ReviewStage;
use App\Http\Controllers\Controller;
use App\Enums\LeaveStatus;
use App\Models\Employee;
use App\Models\LeaveApplication;
use App\Models\PerformanceReview;
use App\Services\AuditLogger;
use App\Services\ExportService;
use App\Services\RecordDocuments;
use App\Support\Export\Document;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Downloads about one person. People may always have their own; anyone else
 * needs to see the record and be allowed to export. Route binding has already
 * hidden records outside the caller's reach.
 */
class RecordExportController extends Controller
{
    public function __construct(
        private readonly RecordDocuments $documents,
        private readonly ExportService $exports,
        private readonly AuditLogger $audit,
    ) {}

    public function employment(Request $request, Employee $employee): Response
    {
        $this->ownOrExporter($request, $employee);
        $format = $this->format($request);

        return $this->send(
            $this->documents->employment($request->user(), $employee),
            $format, "employment-record-{$employee->employee_number}", $employee,
        );
    }

    public function leave(Request $request, Employee $employee): Response
    {
        $this->ownOrExporter($request, $employee);
        // Seeing a record does not by itself open someone's leave.
        abort_unless(Employee::withTrashed()->leaveVisibleTo($request->user())->whereKey($employee->id)->exists(), 403);
        $format = $this->format($request);
        $year = $request->validate(['year' => ['nullable', 'integer', 'between:2000,2100']])['year'] ?? null;
        $employee->loadMissing('department');

        return $this->send(
            $this->documents->leaveStatement($request->user(), $employee, $year === null ? null : (int) $year),
            $format, "leave-statement-{$employee->employee_number}", $employee,
        );
    }

    public function appraisal(Request $request, PerformanceReview $review): Response
    {
        $review->loadMissing('employee.department');
        $this->ownOrExporter($request, $review->employee);
        $format = $this->format($request);

        if ($review->stage !== ReviewStage::Completed) {
            throw ValidationException::withMessages(['review' => ['An appraisal can be downloaded once HR has finalised it.']]);
        }

        return $this->send(
            $this->documents->appraisal($request->user(), $review),
            $format, "appraisal-{$review->employee->employee_number}", $review,
        );
    }

    /** Anyone who can open the application may have it on paper: route binding has checked that. */
    public function leaveApplication(Request $request, LeaveApplication $leave): Response
    {
        $format = $this->format($request);

        if ($leave->status === LeaveStatus::Draft) {
            throw ValidationException::withMessages(['application' => ['A draft can be downloaded once it is submitted.']]);
        }

        return $this->send(
            $this->documents->leaveApplication($request->user(), $leave),
            $format, 'leave-application-'.$leave->reference(), $leave,
        );
    }

    private function ownOrExporter(Request $request, Employee $employee): void
    {
        abort_unless(
            $employee->isOwnedBy($request->user()) || $request->user()->can(PermissionName::ReportsExport->value),
            403,
        );
    }

    private function format(Request $request): string
    {
        return $request->validate(['format' => ['nullable', Rule::in(ExportService::FORMATS)]])['format'] ?? 'pdf';
    }

    private function send(Document $document, string $format, string $name, Model $subject): Response
    {
        $this->audit->record('record.exported', $subject, new: ['document' => $document->title, 'format' => $format]);

        return $this->exports->download($document, $format, $name);
    }
}
