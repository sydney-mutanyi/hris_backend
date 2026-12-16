<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\EmploymentStatus;
use App\Enums\PermissionName;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\Offboarding;
use App\Models\OffboardingTask;
use App\Services\OffboardingService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class OffboardingController extends Controller
{
    private const DETAIL = [
        'employee.department', 'employee.designation', 'employee.user', 'employee.manager.user',
        'employee.department.head.user', 'tasks.completer', 'creator', 'completer',
    ];

    public function __construct(private readonly OffboardingService $offboarding) {}

    /** Exits the caller may see: all for HR, otherwise their own and their people's. */
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(['in_progress', 'completed', 'cancelled'])],
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        $page = Offboarding::query()->visibleTo($request->user())
            ->with('employee.department', 'tasks')
            ->when($filters['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($filters['search'] ?? null, fn ($q, $v) => $q->whereHas('employee', fn ($e) => $e->withTrashed()
                ->where(fn ($e) => $e->where('first_name', 'like', "%{$v}%")->orWhere('last_name', 'like', "%{$v}%")
                    ->orWhere('employee_number', 'like', "%{$v}%"))))
            ->orderByRaw("status = 'in_progress' desc")->orderBy('last_working_day')->orderByDesc('id')
            ->paginate(20);

        return ApiResponse::page($page, fn (Offboarding $o) => $this->summary($o));
    }

    /** The signed-in person's own exit, if one is running. */
    public function mine(Request $request): JsonResponse
    {
        $employee = $request->user()->employee;
        $record = $employee ? Offboarding::where('employee_id', $employee->id)->where('status', 'in_progress')->first() : null;

        return ApiResponse::success($record ? $this->summary($record->load('employee.department', 'tasks')) : null);
    }

    public function show(Request $request, Offboarding $offboarding): JsonResponse
    {
        return $this->respond($request, $offboarding);
    }

    public function store(Request $request): JsonResponse
    {
        $this->permit(PermissionName::OffboardingManage);
        $data = $request->validate([
            'employee_id' => ['required', 'integer', Rule::exists('employees', 'id')->withoutTrashed()],
            ...$this->rules(),
        ]);
        $employee = Employee::findOrFail($data['employee_id']);
        if ($employee->isOwnedBy($request->user())) {
            throw ValidationException::withMessages(['employee_id' => ['Someone else in HR must start your own exit.']]);
        }

        $record = $this->offboarding->start($request->user(), $employee, $data);

        return $this->respond($request, $record, 'Exit started. The clearance checklist is ready.', 201);
    }

    /** An employee gives notice of resignation. */
    public function resign(Request $request): JsonResponse
    {
        $employee = $request->user()->employee;
        abort_unless($employee, 403);
        $data = $request->validate([
            'last_working_day' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'reason' => ['nullable', 'string', 'max:2000'],
        ]);

        $record = $this->offboarding->start($request->user(), $employee, [
            ...$data, 'exit_type' => EmploymentStatus::Resigned->value,
            'notice_given_on' => $this->offboarding->today()->toDateString(),
        ], self: true);

        return $this->respond($request, $record, 'Your notice has been sent to HR.', 201);
    }

    public function update(Request $request, Offboarding $offboarding): JsonResponse
    {
        $this->permit(PermissionName::OffboardingManage);
        $data = $request->validate($this->rules());
        $this->offboarding->update($offboarding, $data);

        return $this->respond($request, $offboarding, 'Exit details saved.');
    }

    public function updateTask(Request $request, Offboarding $offboarding, OffboardingTask $offboardingTask): JsonResponse
    {
        $task = $offboardingTask;
        abort_unless($task->offboarding_id === $offboarding->id, 404);
        $data = $request->validate([
            'status' => ['required', Rule::in(['pending', 'completed', 'not_applicable'])],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);
        $task->setRelation('offboarding', $offboarding->load('employee.user', 'employee.manager.user', 'employee.department.head.user'));
        abort_unless($this->offboarding->mayUpdate($request->user(), $task, $data['status']), 403);
        $this->offboarding->updateTask($request->user(), $task, $data['status'], $data['notes'] ?? null);

        return $this->respond($request, $offboarding, 'Task updated.');
    }

    public function interview(Request $request, Offboarding $offboarding): JsonResponse
    {
        $this->permit(PermissionName::OffboardingManage);
        $data = $request->validate([
            'held_on' => ['required', 'date_format:Y-m-d'],
            'main_reason' => ['required', Rule::in(array_keys(Offboarding::LEAVING_REASONS))],
            'would_return' => ['required', 'boolean'],
            'would_recommend' => ['required', 'boolean'],
            'liked' => ['nullable', 'string', 'max:2000'],
            'improve' => ['nullable', 'string', 'max:2000'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        $this->offboarding->recordInterview($request->user(), $offboarding, $data);

        return $this->respond($request, $offboarding, 'Exit interview saved.');
    }

    public function complete(Request $request, Offboarding $offboarding): JsonResponse
    {
        $this->permit(PermissionName::OffboardingManage);
        $data = $request->validate(['deactivate_account' => ['required', 'boolean']]);
        $this->offboarding->complete($request->user(), $offboarding, $data['deactivate_account']);

        return $this->respond($request, $offboarding->refresh(), 'Exit completed. The employment has ended.');
    }

    public function cancel(Request $request, Offboarding $offboarding): JsonResponse
    {
        $this->permit(PermissionName::OffboardingManage);
        $data = $request->validate(['reason' => ['required', 'string', 'max:1000']]);
        $this->offboarding->cancel($request->user(), $offboarding, $data['reason']);

        return $this->respond($request, $offboarding, 'Exit withdrawn.');
    }

    private function rules(): array
    {
        return [
            'exit_type' => ['required', Rule::in(OffboardingService::exitTypes())],
            'notice_given_on' => ['nullable', 'date_format:Y-m-d'],
            'last_working_day' => ['required', 'date_format:Y-m-d'],
            'reason' => ['nullable', 'string', 'max:2000'],
        ];
    }

    private function summary(Offboarding $o): array
    {
        $open = $o->tasks->where('status', 'pending')->count();

        return [
            'id' => $o->id,
            'reference' => $o->reference(),
            'employee' => [
                'id' => $o->employee->id, 'reference' => $o->employee->reference(), 'full_name' => $o->employee->full_name,
                'employee_number' => $o->employee->employee_number, 'department' => $o->employee->department->name,
            ],
            'exit_type' => $o->exit_type->value,
            'exit_label' => $o->exit_type->label(),
            'last_working_day' => $o->last_working_day->format('Y-m-d'),
            'status' => $o->status,
            'tasks_total' => $o->tasks->count(),
            'tasks_done' => $o->tasks->count() - $open,
        ];
    }

    private function respond(Request $request, Offboarding $offboarding, string $message = 'OK', int $status = 200): JsonResponse
    {
        $o = $offboarding->refresh()->load(self::DETAIL);
        $user = $request->user();
        $manages = $user->can(PermissionName::OffboardingManage->value);
        $own = $o->employee->isOwnedBy($user);
        $open = $o->status === 'in_progress';
        $pending = $o->tasks->where('status', 'pending')->count();
        $due = ! $o->last_working_day->gt($this->offboarding->today());

        return ApiResponse::success([
            ...$this->summary($o),
            'employee' => [
                ...$this->summary($o)['employee'],
                'designation' => $o->employee->designation->title,
                'manager' => $o->employee->manager?->full_name,
                'joined_on' => $o->employee->joined_on->format('Y-m-d'),
            ],
            'notice_given_on' => $o->notice_given_on?->format('Y-m-d'),
            'reason' => $o->reason,
            'raised_by_employee' => $o->raised_by_employee,
            'started_by' => $o->creator?->name,
            'created_at' => $o->created_at->toIso8601String(),
            'completed_by' => $o->completer?->name,
            'completed_at' => $o->completed_at?->toIso8601String(),
            'tasks' => $o->tasks->map(function (OffboardingTask $t) use ($user, $o, $open) {
                $t->setRelation('offboarding', $o);

                return [
                    'id' => $t->id,
                    'title' => $t->title,
                    'category' => $t->category,
                    'assignee_type' => $t->assignee_type,
                    'assignee' => $t->assignee_type === 'hr' ? 'HR' : ($t->assignee()?->name ?? OffboardingTask::LABELS[$t->assignee_type]),
                    'assignee_role' => OffboardingTask::LABELS[$t->assignee_type] ?? $t->assignee_type,
                    'due_on' => $t->due_on->format('Y-m-d'),
                    'status' => $t->status,
                    'notes' => $t->notes,
                    'completed_by' => $t->completer?->name,
                    'completed_at' => $t->completed_at?->toIso8601String(),
                    'can_update' => $open && $this->offboarding->mayUpdate($user, $t, 'completed'),
                ];
            })->values(),
            // HR only: what people say on the way out is confidential.
            'exit_interview' => $manages ? $o->exit_interview : null,
            'leaving_reasons' => $manages ? Offboarding::LEAVING_REASONS : null,
            'leave_outstanding' => $manages || $own ? $this->offboarding->leaveOutstanding($o) : null,
            'abilities' => [
                'manage' => $manages && $open,
                'interview' => $manages && $open,
                'complete' => $manages && $open && ! $own,
                'complete_blocked_by' => match (true) {
                    ! $due => 'The exit can be completed from the last working day, '.$o->last_working_day->format('j M Y').'.',
                    $pending > 0 => "{$pending} clearance ".($pending === 1 ? 'task is' : 'tasks are').' still open.',
                    default => null,
                },
                'deactivate_account' => $o->employee->user?->is_active === true && $user->canManage($o->employee->user),
            ],
        ], $message, $status);
    }
}
