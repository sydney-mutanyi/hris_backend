<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\PermissionName;
use App\Http\Controllers\Controller;
use App\Models\CaseEntry;
use App\Models\Employee;
use App\Models\EmployeeCase;
use App\Services\AuditLogger;
use App\Services\CaseService;
use App\Support\ApiResponse;
use App\Support\PrivateFiles;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Disciplinary cases and grievances. Every opening of a case is audited. */
class CaseController extends Controller
{
    public function __construct(private readonly CaseService $cases) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'view' => ['nullable', Rule::in(['mine', 'all'])],
            'type' => ['nullable', Rule::in(EmployeeCase::TYPES)],
            'status' => ['nullable', Rule::in(EmployeeCase::STATUSES)],
            'employee_id' => ['nullable', 'integer'],
            'search' => ['nullable', 'string', 'max:100'],
            'active_warnings' => ['sometimes', 'boolean'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $user = $request->user();
        $mine = ($filters['view'] ?? 'all') === 'mine';
        $own = $user->employee?->id ?? 0;

        if (! $mine) {
            $this->permit(PermissionName::CasesView);
        }

        $query = EmployeeCase::query()->visibleTo($user)->with('employee.department')
            ->when($mine, fn (Builder $q) => $q->where('employee_id', $own))
            ->when($filters['type'] ?? null, fn (Builder $q, $v) => $q->where('type', $v))
            ->when($filters['status'] ?? null, fn (Builder $q, $v) => $q->where('status', $v))
            ->when($filters['employee_id'] ?? null, fn (Builder $q, $v) => $q
                ->where(fn (Builder $c) => $c->where('employee_id', $v)->orWhere('respondent_employee_id', $v)))
            ->when($request->boolean('active_warnings'), fn (Builder $q) => $q
                ->whereDate('warning_expires_on', '>', now()->toDateString())
                ->where(fn (Builder $a) => $a->whereNull('appeal_outcome')->orWhere('appeal_outcome', '!=', 'overturned')));

        // Titles are encrypted, so only names and numbers can be searched.
        foreach (preg_split('/\s+/', trim($filters['search'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) as $word) {
            $term = '%'.addcslashes($word, '%_\\').'%';
            $query->whereHas('employee', fn (Builder $e) => $e->where(fn (Builder $e) => $e
                ->where('first_name', 'like', $term)->orWhere('last_name', 'like', $term)
                ->orWhere('employee_number', 'like', $term)));
        }

        return ApiResponse::page($query->latest('id')->paginate(20), fn (EmployeeCase $c) => $this->summary($request, $c));
    }

    public function store(Request $request): JsonResponse
    {
        $this->permit(PermissionName::CasesManage);
        $data = $request->validate([
            'type' => ['required', Rule::in(EmployeeCase::TYPES)],
            'employee_id' => ['required', 'integer'],
            'respondent_employee_id' => ['nullable', 'integer', 'prohibited_unless:type,grievance'],
            'title' => ['required', 'string', 'max:200'],
            'details' => ['required', 'string', 'max:10000'],
            'incident_on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
        ]);
        $visible = fn (int $id) => Employee::withTrashed()->visibleTo($request->user())->findOrFail($id);
        $case = $this->cases->create($request->user(), $data['type'], $visible($data['employee_id']),
            isset($data['respondent_employee_id']) ? $visible($data['respondent_employee_id']) : null,
            ['title' => $data['title'], 'details' => $data['details'], 'incident_on' => $data['incident_on'] ?? null]);

        return $this->detail($request, $case, $case->type === 'grievance' ? 'Grievance recorded.' : 'Case opened.', 201);
    }

    /** A manager reports an incident; they see nothing of the case afterwards. */
    public function report(Request $request): JsonResponse
    {
        $this->permit(PermissionName::CasesReport);
        $data = $request->validate([
            'employee_id' => ['required', 'integer'],
            'title' => ['required', 'string', 'max:200'],
            'details' => ['required', 'string', 'max:10000'],
            'incident_on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'attachment' => PrivateFiles::rules(required: false),
        ]);
        $employee = Employee::query()->visibleTo($request->user())->findOrFail($data['employee_id']);
        abort_if($employee->isOwnedBy($request->user()), 403);

        $this->cases->report($request->user(), $employee,
            ['title' => $data['title'], 'details' => $data['details'], 'incident_on' => $data['incident_on'] ?? null],
            $request->file('attachment'));

        return ApiResponse::success(message: 'Reported to HR. HR will decide what happens next.', status: 201);
    }

    public function show(Request $request, int $employeeCase, AuditLogger $audit): JsonResponse
    {
        $case = $this->find($request, $employeeCase);
        $audit->record('case.viewed', $case);

        return $this->detail($request, $case);
    }

    public function open(Request $request, int $employeeCase): JsonResponse
    {
        $case = $this->managed($request, $employeeCase);

        return $this->detail($request, $this->cases->open($request->user(), $case), 'Case opened.');
    }

    public function dismiss(Request $request, int $employeeCase): JsonResponse
    {
        $case = $this->managed($request, $employeeCase);
        $data = $request->validate(['reason' => ['required', 'string', 'max:2000']]);

        return $this->detail($request, $this->cases->dismiss($request->user(), $case, $data['reason']), 'Not taken forward.');
    }

    public function notice(Request $request, int $employeeCase): JsonResponse
    {
        $case = $this->managed($request, $employeeCase);
        $data = $request->validate([
            'notice_text' => ['required', 'string', 'max:10000'],
            'response_due_on' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $case = $this->cases->issueNotice($request->user(), $case, $data['notice_text'], $data['response_due_on'] ?? null);

        return $this->detail($request, $case, 'Notice issued. The employee can now see it.');
    }

    public function hearing(Request $request, int $employeeCase): JsonResponse
    {
        $case = $this->managed($request, $employeeCase);
        $data = $request->validate([
            'hearing_at' => ['required', 'date_format:Y-m-d\TH:i'],
            'hearing_location' => ['nullable', 'string', 'max:200'],
        ]);
        $case = $this->cases->scheduleHearing($request->user(), $case, $data['hearing_at'], $data['hearing_location'] ?? null);

        return $this->detail($request, $case, 'Hearing scheduled.');
    }

    public function decide(Request $request, int $employeeCase): JsonResponse
    {
        $case = $this->managed($request, $employeeCase);
        $data = $request->validate([
            'outcome' => ['required', 'string', 'max:30'],
            'outcome_text' => ['required', 'string', 'max:10000'],
            'warning_expires_on' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $case = $this->cases->decide($request->user(), $case, $data['outcome'], $data['outcome_text'],
            $data['warning_expires_on'] ?? null);

        return $this->detail($request, $case, 'Decision recorded.');
    }

    public function appeal(Request $request, int $employeeCase): JsonResponse
    {
        $case = $this->find($request, $employeeCase);
        abort_unless($case->concerns($request->user()), 403);
        $data = $request->validate(['appeal_text' => ['required', 'string', 'max:10000']]);

        return $this->detail($request, $this->cases->appeal($request->user(), $case, $data['appeal_text']), 'Appeal sent to HR.');
    }

    public function appealDecision(Request $request, int $employeeCase): JsonResponse
    {
        $case = $this->managed($request, $employeeCase);
        $data = $request->validate([
            'appeal_outcome' => ['required', Rule::in(EmployeeCase::APPEAL_OUTCOMES)],
            'appeal_outcome_text' => ['required', 'string', 'max:10000'],
        ]);
        $case = $this->cases->decideAppeal($request->user(), $case, $data['appeal_outcome'], $data['appeal_outcome_text']);

        return $this->detail($request, $case, 'Appeal decided.');
    }

    public function close(Request $request, int $employeeCase): JsonResponse
    {
        $case = $this->managed($request, $employeeCase);
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:2000']]);

        return $this->detail($request, $this->cases->close($request->user(), $case, $data['reason'] ?? null), 'Case closed.');
    }

    public function entry(Request $request, int $employeeCase): JsonResponse
    {
        $case = $this->find($request, $employeeCase);
        $employee = $case->concerns($request->user());
        abort_unless($employee || $this->manages($request, $case), 403);
        $data = $request->validate([
            'body' => ['required_without:attachment', 'nullable', 'string', 'max:10000'],
            'attachment' => PrivateFiles::rules(required: false),
            'visible_to_employee' => ['sometimes', 'boolean'],
        ]);

        $this->cases->addEntry($request->user(), $case, $data['body'] ?? null, $request->file('attachment'),
            $request->boolean('visible_to_employee'));

        return $this->detail($request, $case, $employee ? 'Response sent to HR.' : 'Added to the case.', 201);
    }

    public function attachment(Request $request, int $employeeCase, int $entry, AuditLogger $audit): StreamedResponse
    {
        $case = $this->find($request, $employeeCase);
        $found = CaseEntry::where('employee_case_id', $case->id)->findOrFail($entry);
        abort_unless($case->isHandledBy($request->user()) || $found->visible_to_employee, 404);
        $audit->record('case.file_downloaded', $case);

        return PrivateFiles::download($found->attachment_path, $found->attachment_name);
    }

    /** Cases outside the caller's view are reported as missing. */
    private function find(Request $request, int $id): EmployeeCase
    {
        return EmployeeCase::query()->visibleTo($request->user())->with('employee.user', 'respondent')->findOrFail($id);
    }

    private function managed(Request $request, int $id): EmployeeCase
    {
        $case = $this->find($request, $id);
        abort_unless($this->manages($request, $case), 403);

        return $case;
    }

    private function manages(Request $request, EmployeeCase $case): bool
    {
        return $case->isHandledBy($request->user()) && $request->user()->can(PermissionName::CasesManage->value);
    }

    private function person(?Employee $e): ?array
    {
        return $e ? [
            'id' => $e->id, 'reference' => $e->reference(), 'full_name' => $e->full_name,
            'employee_number' => $e->employee_number, 'department' => $e->department?->name,
        ] : null;
    }

    private function summary(Request $request, EmployeeCase $c): array
    {
        $staff = $c->isHandledBy($request->user());

        return [
            'id' => $c->id,
            'reference' => $c->reference(),
            'type' => $c->type,
            'status' => $c->status,
            // The employee reads the notice, not HR's own summary.
            'title' => $staff ? $c->title : null,
            'employee' => $this->person($c->employee),
            'outcome' => $c->decided_at ? $c->outcome : null,
            'warning_expires_on' => $c->warning_expires_on?->format('Y-m-d'),
            'hearing_at' => $c->hearing_at?->format('Y-m-d\TH:i'),
            'created_at' => $c->created_at->toIso8601String(),
        ];
    }

    private function detail(Request $request, EmployeeCase $record, string $message = 'OK', int $status = 200): JsonResponse
    {
        $c = EmployeeCase::with('employee.department', 'employee.user', 'respondent.department', 'reporter', 'decider',
            'entries.author')->findOrFail($record->id);
        $user = $request->user();
        $staff = $c->isHandledBy($user);
        $manage = $staff && $user->can(PermissionName::CasesManage->value);
        $own = $c->concerns($user);

        $data = [
            ...$this->summary($request, $c),
            'notice_text' => $c->notice_text,
            'notice_issued_at' => $c->notice_issued_at?->toIso8601String(),
            'response_due_on' => $c->response_due_on?->format('Y-m-d'),
            'hearing_location' => $c->hearing_location,
            'outcome_text' => $c->outcome_text,
            'decided_at' => $c->decided_at?->toIso8601String(),
            'appeal_text' => $c->appeal_text,
            'appealed_at' => $c->appealed_at?->toIso8601String(),
            'appeal_outcome' => $c->appeal_outcome,
            'appeal_outcome_text' => $c->appeal_outcome_text,
            'closed_at' => $c->closed_at?->toIso8601String(),
            'entries' => $c->entries->filter(fn (CaseEntry $e) => $staff || $e->visible_to_employee)
                ->map(fn (CaseEntry $e) => [
                    'id' => $e->id, 'kind' => $e->kind, 'body' => $e->body,
                    'visible_to_employee' => $e->visible_to_employee,
                    'attachment_name' => $e->attachment_name,
                    // The employee sees "HR" rather than a colleague's name, except on their own entries.
                    'author' => $staff || $e->user_id === $user->id ? $e->author->name : 'HR',
                    'created_at' => $e->created_at->toIso8601String(),
                ])->values(),
            'abilities' => [
                'manage' => $manage,
                'next' => $manage ? $this->cases->nextSteps($c) : [],
                'note' => $manage,
                'respond' => $own && in_array($c->status, ['notice_issued', 'hearing_scheduled'], true),
                'appeal' => $own && $c->status === 'decided' && $c->type === 'disciplinary',
            ],
        ];

        if ($staff) {
            $data += [
                'details' => $c->details,
                'incident_on' => $c->incident_on?->format('Y-m-d'),
                'respondent' => $this->person($c->respondent),
                'reported_by' => $c->reporter?->name,
                'decided_by' => $c->decider?->name,
                'close_reason' => $c->close_reason,
                'employee_sees' => $this->cases->employeeSees($c),
            ];
        }

        return ApiResponse::success($data, $message, $status);
    }
}
