<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\PermissionName;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\Equipment;
use App\Models\Onboarding;
use App\Models\OnboardingTask;
use App\Models\OnboardingTemplate;
use App\Models\OnboardingTemplateTask as Item;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\OnboardingService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class OnboardingController extends Controller
{
    private const PROGRESS = ['employee.department', 'tasks'];

    public function __construct(
        private readonly OnboardingService $onboarding,
        private readonly AuditLogger $audit,
    ) {}

    public function templates(): JsonResponse
    {
        $this->permit(PermissionName::OnboardingView, PermissionName::OnboardingManage);

        return ApiResponse::success(OnboardingTemplate::with('department', 'tasks')->orderBy('name')->get()
            ->map(fn ($t) => $this->template($t)));
    }

    public function saveTemplate(Request $request, ?OnboardingTemplate $template = null): JsonResponse
    {
        $this->permit(PermissionName::OnboardingManage);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150', Rule::unique('onboarding_templates', 'name')->ignore($template)],
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
            'is_active' => ['required', 'boolean'],
            'is_self_service' => ['sometimes', 'boolean'],
            'self_service_days' => ['sometimes', 'nullable', 'integer', 'between:1,3650'],
            'tasks' => ['required', 'array', 'min:1', 'max:100'],
            ...$this->taskRules('tasks.*.'),
            'tasks.*.due_offset_days' => ['required', 'integer', 'between:-90,365'],
        ]);

        $creating = $template === null;
        $template ??= new OnboardingTemplate;

        DB::transaction(function () use ($template, $data) {
            $template->fill(array_diff_key($data, ['tasks' => true]))->save();
            $template->tasks()->delete();

            foreach (array_values($data['tasks']) as $position => $task) {
                $template->tasks()->create([...$this->normalise($task), 'position' => $position]);
            }

            $this->audit->record('onboarding.template_saved', $template);
        });

        return ApiResponse::success($this->template($template->load('department', 'tasks')),
            $creating ? 'Checklist created.' : 'Checklist updated.', $creating ? 201 : 200);
    }

    /** Progress of every onboarding. */
    public function index(Request $request): JsonResponse
    {
        $this->permit(PermissionName::OnboardingView);
        $filters = $request->validate(['status' => ['nullable', Rule::in(['in_progress', 'completed', 'cancelled'])]]);

        $page = Onboarding::with(self::PROGRESS)
            ->when($filters['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->latest('id')->paginate(20);

        return ApiResponse::page($page, fn (Onboarding $o) => $this->summary($o));
    }

    /** The signed-in employee's own checklist. */
    public function mine(Request $request): JsonResponse
    {
        $employee = $request->user()->employee;
        $record = $employee ? Onboarding::where('employee_id', $employee->id)->latest('id')->first() : null;

        return $record ? $this->respond($request, $record) : ApiResponse::success(null);
    }

    public function selfOptions(Request $request): JsonResponse
    {
        return ApiResponse::success($this->onboarding->selfServiceTemplates($request->user()->employee)
            ->map(fn ($t) => $t->only(['id', 'name']))->values());
    }

    /** An employee starts their own onboarding, dated today. */
    public function selfStart(Request $request): JsonResponse
    {
        $employee = $request->user()->employee;
        abort_unless($employee, 403);
        $data = $request->validate([
            'template_ids' => ['required', 'array', 'min:1'],
            'template_ids.*' => ['integer', 'distinct'],
        ]);

        $record = $this->onboarding->start($request->user(), $employee, $data['template_ids'],
            now(config('app.org_timezone'))->toDateString(), self: true);

        return $this->respond($request, $record, 'Onboarding started.', 201);
    }

    public function show(Request $request, Onboarding $onboarding): JsonResponse
    {
        $own = $onboarding->employee->user_id === $request->user()->id;
        abort_unless($own || $request->user()->can(PermissionName::OnboardingView->value), 404);

        return $this->respond($request, $onboarding);
    }

    public function store(Request $request): JsonResponse
    {
        $this->permit(PermissionName::OnboardingManage);
        $data = $request->validate([
            'employee_id' => ['required', 'integer', Rule::exists('employees', 'id')->withoutTrashed()],
            'template_ids' => ['required', 'array', 'min:1'],
            'template_ids.*' => ['integer', 'distinct'],
            'started_on' => ['required', 'date_format:Y-m-d'],
        ]);

        $record = $this->onboarding->start($request->user(), Employee::findOrFail($data['employee_id']),
            $data['template_ids'], $data['started_on']);

        return $this->respond($request, $record, 'Onboarding started.', 201);
    }

    public function cancel(Request $request, Onboarding $onboarding): JsonResponse
    {
        $this->permit(PermissionName::OnboardingManage);
        $this->onboarding->cancel($onboarding);

        return $this->respond($request, $onboarding->refresh(), 'Onboarding cancelled.');
    }

    public function addTask(Request $request, Onboarding $onboarding): JsonResponse
    {
        $this->permit(PermissionName::OnboardingManage);
        $data = $request->validate([...$this->taskRules(''), 'due_on' => ['required', 'date_format:Y-m-d']]);
        $this->onboarding->addTask($onboarding, $this->normalise($data));

        return $this->respond($request, $onboarding->refresh(), 'Task added.', 201);
    }

    /** Tasks the caller is responsible for. */
    public function myTasks(Request $request): JsonResponse
    {
        $filters = $request->validate(['status' => ['nullable', Rule::in(['pending', 'completed', 'not_applicable'])]]);

        $page = OnboardingTask::query()->assignedTo($request->user())
            ->whereHas('onboarding', fn ($q) => $q->where('status', '!=', 'cancelled'))
            ->where('status', $filters['status'] ?? 'pending')
            // Everyone who might be named as responsible, for a list spanning several joiners.
            ->with('onboarding.employee.user', 'onboarding.employee.manager.user', 'onboarding.employee.department.head.user')
            ->orderBy('due_on')->orderBy('id')->paginate(50);

        return ApiResponse::page($page, fn (OnboardingTask $t) => [
            ...$this->task($request->user(), $t),
            'employee' => $t->onboarding->employee->full_name,
        ]);
    }

    public function updateTask(Request $request, OnboardingTask $task): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(['pending', 'completed', 'not_applicable'])],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);
        $task->load('onboarding.employee');
        abort_unless($this->onboarding->mayUpdate($request->user(), $task, $data['status']), 403);
        $task = $this->onboarding->updateTask($request->user(), $task, $data['status'], $data['notes'] ?? null);

        return ApiResponse::success($this->task($request->user(), $task->load('onboarding.employee')), 'Task updated.');
    }

    public function equipment(Request $request, Employee $employee): JsonResponse
    {
        abort_unless($employee->isOwnedBy($request->user())
            || $request->user()->can(PermissionName::OnboardingView->value), 403);

        return ApiResponse::success(Equipment::where('employee_id', $employee->id)->latest('assigned_on')->get()
            ->map(fn ($e) => $this->item($e)));
    }

    public function assignEquipment(Request $request, Employee $employee): JsonResponse
    {
        $this->permit(PermissionName::OnboardingManage);
        $data = $request->validate([
            'item' => ['required', 'string', 'max:150'],
            'serial_number' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:500'],
            'assigned_on' => ['required', 'date_format:Y-m-d'],
        ]);
        $record = Equipment::create([...$data, 'employee_id' => $employee->id, 'assigned_by' => $request->user()->id]);
        $this->audit->record('equipment.assigned', $record);

        return ApiResponse::success($this->item($record), 'Equipment recorded.', 201);
    }

    public function returnEquipment(Request $request, Equipment $equipment): JsonResponse
    {
        $this->permit(PermissionName::OnboardingManage);
        $data = $request->validate([
            'returned_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.$equipment->assigned_on->format('Y-m-d')],
        ]);
        $equipment->fill($data)->save();
        $this->audit->record('equipment.returned', $equipment);

        return ApiResponse::success($this->item($equipment), 'Return recorded.');
    }

    private function taskRules(string $prefix): array
    {
        return [
            "{$prefix}title" => ['required', 'string', 'max:200'],
            "{$prefix}description" => ['nullable', 'string', 'max:2000'],
            "{$prefix}category" => ['required', Rule::in(Item::CATEGORIES)],
            "{$prefix}type" => ['required', Rule::in(Item::TYPES)],
            "{$prefix}assignee_type" => ['required', Rule::in(Item::ASSIGNEES)],
            "{$prefix}assignee_user_id" => ['nullable', "required_if:{$prefix}assignee_type,user", 'integer',
                Rule::exists('users', 'id')->where('is_active', true)],
        ];
    }

    private function normalise(array $task): array
    {
        // A named person is kept only when the task is assigned to one.
        if ($task['assignee_type'] !== 'user') {
            $task['assignee_user_id'] = null;
        }

        // A policy is acknowledged by the person joining.
        if ($task['type'] === 'acknowledgement') {
            $task['assignee_type'] = 'employee';
            $task['assignee_user_id'] = null;
        }

        return $task;
    }

    private function template(OnboardingTemplate $t): array
    {
        return [
            'id' => $t->id, 'name' => $t->name, 'is_active' => $t->is_active, 'is_self_service' => $t->is_self_service,
            'self_service_days' => $t->self_service_days,
            'department_id' => $t->department_id, 'department' => $t->department?->name,
            'tasks' => $t->tasks->map->only(['title', 'description', 'category', 'type', 'assignee_type',
                'assignee_user_id', 'due_offset_days'])->values(),
        ];
    }

    private function summary(Onboarding $o): array
    {
        $today = now(config('app.org_timezone'))->toDateString();
        $total = $o->tasks->count();
        $done = $o->tasks->where('status', '!=', 'pending')->count();

        return [
            'id' => $o->id,
            'reference' => $o->reference(),
            'status' => $o->status,
            'started_on' => $o->started_on->format('Y-m-d'),
            'employee' => [
                'id' => $o->employee->id, 'reference' => $o->employee->reference(), 'full_name' => $o->employee->full_name,
                'department' => $o->employee->department->name,
            ],
            'tasks_total' => $total,
            'tasks_done' => $done,
            'tasks_overdue' => $o->status === 'in_progress'
                ? $o->tasks->filter(fn ($t) => $t->status === 'pending' && $t->due_on->format('Y-m-d') < $today)->count()
                : 0,
            'progress' => $total ? (int) round($done * 100 / $total) : 0,
        ];
    }

    private function task(User $user, OnboardingTask $t): array
    {
        $open = $t->onboarding->status !== 'cancelled';

        return [
            ...$t->only(['id', 'title', 'description', 'category', 'type', 'assignee_type', 'status', 'notes']),
            'onboarding_id' => $t->employee_onboarding_id,
            'due_on' => $t->due_on->format('Y-m-d'),
            'assignee' => $t->assignee()?->name ?? ($t->assignee_type === 'hr' ? 'HR' : 'Not yet assigned'),
            'completed_on' => $t->completed_at?->timezone(config('app.org_timezone'))->format('Y-m-d'),
            'completed_by' => $t->completed_by ? User::whereKey($t->completed_by)->value('name') : null,
            'can_complete' => $open && $this->onboarding->mayUpdate($user, $t, 'completed'),
            'can_waive' => $open && $this->onboarding->mayUpdate($user, $t, 'not_applicable'),
        ];
    }

    private function item(Equipment $e): array
    {
        return [
            ...$e->only(['id', 'asset_id', 'item', 'serial_number', 'notes', 'condition_out', 'condition_in']),
            'assigned_on' => $e->assigned_on->format('Y-m-d'),
            'returned_on' => $e->returned_on?->format('Y-m-d'),
        ];
    }

    private function respond(Request $request, Onboarding $record, string $message = 'OK', int $status = 200): JsonResponse
    {
        $o = Onboarding::with([...self::PROGRESS, 'employee.user', 'employee.manager.user', 'employee.department.head.user'])
            ->findOrFail($record->id);

        return ApiResponse::success([
            ...$this->summary($o),
            'tasks' => $o->tasks->map(fn (OnboardingTask $t) => $this->task($request->user(), $t->setRelation('onboarding', $o)))->values(),
            'abilities' => ['manage' => $request->user()->can(PermissionName::OnboardingManage->value)],
        ], $message, $status);
    }
}
