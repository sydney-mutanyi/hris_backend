<?php

namespace App\Services;

use App\Enums\PermissionName;
use App\Models\Employee;
use App\Models\Onboarding;
use App\Models\OnboardingTask;
use App\Models\OnboardingTemplate;
use App\Models\ProfileChangeRequest;
use App\Models\User;
use App\Notifications\AppNotification;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OnboardingService
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly Notifier $notifier,
        private readonly EmployeeLifecycle $lifecycle,
    ) {}

    /** Checklists the employee may start for themselves. Empty once they have been onboarded. */
    public function selfServiceTemplates(?Employee $employee): Collection
    {
        if (! $employee?->employment_status->isCurrent() || $this->hasOnboarded($employee)) {
            return new Collection;
        }

        return $this->selfService($this->templatesFor($employee), $employee)->whereHas('tasks')->orderBy('name')->get();
    }

    /**
     * Starts every checklist that applies to a newly recorded person, if HR keeps any.
     * Due dates count from the first day of work, or from today if that has passed.
     */
    public function startForNewStarter(User $actor, Employee $employee): ?Onboarding
    {
        if (! $actor->can(PermissionName::OnboardingManage->value) || ! $employee->employment_status->isCurrent()) {
            return null;
        }

        $ids = $this->templatesFor($employee)->whereHas('tasks')->pluck('id')->all();

        if ($ids === []) {
            return null;
        }

        $today = now(config('app.org_timezone'))->toDateString();
        $joined = $employee->joined_on->format('Y-m-d');

        return $this->start($actor, $employee, $ids, max($today, $joined));
    }

    /** @param list<int> $templateIds */
    public function start(User $actor, Employee $employee, array $templateIds, string $startedOn, bool $self = false): Onboarding
    {
        return DB::transaction(function () use ($actor, $employee, $templateIds, $startedOn, $self) {
            $employee = Employee::lockForUpdate()->findOrFail($employee->id);

            if (! $employee->employment_status->isCurrent()) {
                $this->fail('employee_id', 'Only current employees can be onboarded.');
            }

            if (Onboarding::where('employee_id', $employee->id)->where('status', 'in_progress')->exists()) {
                $this->fail('employee_id', 'This employee already has onboarding in progress.');
            }

            // Checked under the lock, so a repeated request cannot start a second one.
            if ($self && $this->hasOnboarded($employee)) {
                $this->fail('template_ids', 'You have already been onboarded. Ask HR if you need another checklist.');
            }

            $templates = $this->templatesFor($employee)->with('tasks')->whereIn('id', $templateIds)
                ->when($self, fn ($q) => $this->selfService($q, $employee))
                ->get();

            if ($templates->count() !== count($templateIds)) {
                $this->fail('template_ids', $self
                    ? 'Choose from the checklists offered to you.'
                    : "Choose active checklists that apply to the employee's department.");
            }

            $tasks = $templates->flatMap->tasks;

            if ($tasks->isEmpty()) {
                $this->fail('template_ids', 'The chosen checklists contain no tasks.');
            }

            $onboarding = Onboarding::create([
                'employee_id' => $employee->id, 'started_on' => $startedOn, 'created_by' => $actor->id,
            ]);
            $start = CarbonImmutable::parse($startedOn);

            foreach ($tasks as $task) {
                $onboarding->tasks()->create([
                    ...$task->only(['title', 'description', 'category', 'type', 'assignee_type', 'assignee_user_id']),
                    'due_on' => $start->addDays($task->due_offset_days)->toDateString(),
                ]);
            }

            $this->audit->record('onboarding.started', $onboarding, new: ['employee_id' => $employee->id]);
            $this->notifyAssignees($onboarding);

            return $onboarding;
        });
    }

    public function addTask(Onboarding $onboarding, array $data): OnboardingTask
    {
        return DB::transaction(function () use ($onboarding, $data) {
            $onboarding = Onboarding::lockForUpdate()->findOrFail($onboarding->id);

            if ($onboarding->status === 'cancelled') {
                $this->fail('title', 'This onboarding was cancelled.');
            }

            $task = $onboarding->tasks()->create($data);
            $this->refresh($onboarding);
            $this->audit->record('onboarding.task_added', $task);
            $assignee = $task->load('onboarding.employee')->assignee();
            $this->notifier->send([$assignee], $this->assignmentMessage());

            return $task;
        });
    }

    public function mayUpdate(User $user, OnboardingTask $task, string $status): bool
    {
        $manages = $user->can(PermissionName::OnboardingManage->value);

        // Only the person themselves can acknowledge a policy.
        if ($task->type === 'acknowledgement' && $status === 'completed') {
            return $task->onboarding->employee->user_id === $user->id;
        }

        // Setting a task aside is an HR decision.
        if ($status === 'not_applicable') {
            return $manages;
        }

        return $manages || OnboardingTask::query()->assignedTo($user)->whereKey($task->id)->exists();
    }

    public function updateTask(User $actor, OnboardingTask $task, string $status, ?string $notes): OnboardingTask
    {
        return DB::transaction(function () use ($actor, $task, $status, $notes) {
            $onboarding = Onboarding::lockForUpdate()->findOrFail($task->employee_onboarding_id);

            if ($onboarding->status === 'cancelled') {
                $this->fail('status', 'This onboarding was cancelled.');
            }

            // Done once the details are on the record, or sent to HR and waiting for approval.
            if ($status === 'completed' && $task->type === 'profile') {
                $employee = $onboarding->employee;
                $missing = $this->lifecycle->missingProfile($employee);

                if ($missing !== [] && ! ProfileChangeRequest::where('employee_id', $employee->id)->where('status', 'pending')->exists()) {
                    $this->fail('status', 'Still missing: '.implode(', ', $missing).'. Fill these in under My record, then try again.');
                }
            }

            if ($status === 'completed' && $task->type === 'equipment' && blank($notes)) {
                $this->fail('notes', 'Record what was issued, including any serial number.');
            }

            $done = $status !== 'pending';
            $task->forceFill([
                'status' => $status, 'notes' => $notes,
                'completed_by' => $done ? $actor->id : null, 'completed_at' => $done ? now() : null,
            ])->save();

            $this->refresh($onboarding);
            $this->audit->record('onboarding.task_updated', $task, new: ['status' => $status]);

            return $task;
        });
    }

    public function cancel(Onboarding $onboarding): void
    {
        if ($onboarding->status === 'in_progress') {
            $onboarding->forceFill(['status' => 'cancelled'])->save();
            $this->audit->record('onboarding.cancelled', $onboarding);
        }
    }

    public function cancelFor(Employee $employee): void
    {
        Onboarding::where('employee_id', $employee->id)->where('status', 'in_progress')->get()
            ->each(fn (Onboarding $o) => $this->cancel($o));
    }

    /** Active checklists that apply to the employee's department. */
    private function templatesFor(Employee $employee): Builder
    {
        return OnboardingTemplate::query()->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('department_id')->orWhere('department_id', $employee->department_id));
    }

    /** Narrows to checklists the employee may start, counting the days HR allows after joining. */
    private function selfService(Builder $query, Employee $employee): Builder
    {
        $today = CarbonImmutable::parse(now(config('app.org_timezone'))->toDateString());
        // Someone whose start date is still ahead counts as joining today.
        $served = max(0, (int) CarbonImmutable::parse($employee->joined_on->format('Y-m-d'))->diffInDays($today, false));

        return $query->where('is_self_service', true)
            ->where(fn ($q) => $q->whereNull('self_service_days')->orWhere('self_service_days', '>=', $served));
    }

    private function hasOnboarded(Employee $employee): bool
    {
        return Onboarding::where('employee_id', $employee->id)->where('status', '!=', 'cancelled')->exists();
    }

    private function refresh(Onboarding $onboarding): void
    {
        $open = $onboarding->tasks()->where('status', 'pending')->exists();
        $onboarding->forceFill([
            'status' => $open ? 'in_progress' : 'completed',
            'completed_at' => $open ? null : ($onboarding->completed_at ?? now()),
        ])->save();
    }

    private function notifyAssignees(Onboarding $onboarding): void
    {
        $users = $onboarding->tasks()->with('onboarding.employee.manager.user', 'onboarding.employee.department.head.user')
            ->get()->map(fn (OnboardingTask $t) => $t->assignee());

        if ($onboarding->tasks()->where('assignee_type', 'hr')->exists()) {
            $users = $users->concat(User::permission(PermissionName::OnboardingManage->value)->get());
        }

        $this->notifier->send($users, $this->assignmentMessage());
    }

    private function assignmentMessage(): AppNotification
    {
        return new AppNotification('onboarding', 'Onboarding task assigned',
            'You have onboarding tasks to complete.', '/onboarding/tasks');
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => [$message]]);
    }
}
