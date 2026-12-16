<?php

namespace App\Services;

use App\Enums\EmploymentStatus;
use App\Enums\PermissionName;
use App\Models\Employee;
use App\Models\Equipment;
use App\Models\Offboarding;
use App\Models\OffboardingTask;
use App\Models\User;
use App\Notifications\AppNotification;
use App\Services\Leave\BalanceService;
use App\Services\Leave\LeaveCalendar;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A person's way out. The exit runs as a checklist; completing it changes the
 * employment status, which in turn closes leave, contracts and reviews.
 */
class OffboardingService
{
    /**
     * The standard clearance, as [assignee, category, title, days relative to the last working day].
     * A task dated before notice was given falls due on the day of notice.
     */
    private const CHECKLIST = [
        ['hr', 'documents', 'Confirm the exit in writing to the employee', -999],
        ['manager', 'handover', 'Agree a handover plan and who takes over each duty', -10],
        ['employee', 'handover', 'Hand over work in progress, files and shared passwords', -1],
        ['hr', 'interview', 'Hold the exit interview', -2],
        ['hr', 'access', 'Remove access to systems, email and premises', 0],
        ['hr', 'finance', 'Settle final dues: pay to the last day and leave days outstanding', 0],
        ['hr', 'documents', 'Issue the certificate of service', 7],
    ];

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly Notifier $notifier,
        private readonly EmployeeService $employees,
        private readonly BalanceService $balances,
        private readonly LeaveCalendar $calendar,
    ) {}

    public function today(): CarbonImmutable
    {
        return CarbonImmutable::parse(now(config('app.org_timezone'))->toDateString());
    }

    /** @param array{exit_type: string, notice_given_on: ?string, last_working_day: string, reason: ?string} $data */
    public function start(User $actor, Employee $employee, array $data, bool $self = false): Offboarding
    {
        return DB::transaction(function () use ($actor, $employee, $data, $self) {
            $employee = Employee::lockForUpdate()->findOrFail($employee->id);

            if ($employee->trashed() || ! $employee->employment_status->isCurrent()) {
                $this->fail('employee_id', 'Only current employees can be offboarded.');
            }

            if (Offboarding::where('employee_id', $employee->id)->where('status', 'in_progress')->exists()) {
                $this->fail('employee_id', $self
                    ? 'Your notice is already with HR.'
                    : 'An exit is already in progress for this employee.');
            }

            $notice = isset($data['notice_given_on']) ? CarbonImmutable::parse($data['notice_given_on']) : null;
            $last = CarbonImmutable::parse($data['last_working_day']);

            if ($notice && $last->lt($notice)) {
                $this->fail('last_working_day', 'The last working day cannot be before notice was given.');
            }

            $offboarding = Offboarding::create([
                'employee_id' => $employee->id,
                'exit_type' => $data['exit_type'],
                'notice_given_on' => $notice?->toDateString(),
                'last_working_day' => $last->toDateString(),
                'reason' => $data['reason'] ?? null,
                'raised_by_employee' => $self,
                'created_by' => $actor->id,
            ]);

            $start = $notice ?? $this->today();
            $due = fn (int $days) => ($days === -999 ? $start : $last->addDays($days))->max($start)->toDateString();

            foreach (self::CHECKLIST as [$assignee, $category, $title, $days]) {
                // A task for a supervisor nobody holds goes to HR.
                if ($assignee === 'manager' && ! $employee->manager_id) {
                    $assignee = 'hr';
                }

                $offboarding->tasks()->create(compact('title', 'category') + [
                    'assignee_type' => $assignee, 'due_on' => $due($days),
                ]);
            }

            // Everything issued and not yet back.
            Equipment::where('employee_id', $employee->id)->whereNull('returned_on')->orderBy('assigned_on')->get()
                ->each(fn (Equipment $item) => $offboarding->tasks()->create([
                    'title' => 'Collect '.$item->item.($item->serial_number ? " (serial {$item->serial_number})" : ''),
                    'category' => 'assets', 'assignee_type' => 'hr', 'equipment_id' => $item->id, 'due_on' => $due(0),
                ]));

            $this->audit->record('offboarding.started', $offboarding, new: [
                'employee_id' => $employee->id, 'exit_type' => $data['exit_type'], 'last_working_day' => $last->toDateString(),
            ]);
            $this->notifyStart($offboarding->load('employee.manager.user', 'employee.department.head.user', 'employee.user'), $self);

            return $offboarding;
        });
    }

    /** Who may tick a task: the person responsible, or HR. */
    public function mayUpdate(User $user, OffboardingTask $task, string $status): bool
    {
        $manages = $user->can(PermissionName::OffboardingManage->value);

        if ($status === 'not_applicable') {
            return $manages;
        }

        return $manages || ($task->assignee_type !== 'hr' && $task->assignee()?->is($user));
    }

    public function updateTask(User $actor, OffboardingTask $task, string $status, ?string $notes): OffboardingTask
    {
        return DB::transaction(function () use ($actor, $task, $status, $notes) {
            $offboarding = Offboarding::lockForUpdate()->findOrFail($task->offboarding_id);
            $this->ensureOpen($offboarding, 'status');

            $done = $status !== 'pending';
            $task->forceFill([
                'status' => $status, 'notes' => $notes,
                'completed_by' => $done ? $actor->id : null, 'completed_at' => $done ? now() : null,
            ])->save();

            // Collecting an item closes it on the equipment register.
            if ($task->equipment_id) {
                Equipment::whereKey($task->equipment_id)->update([
                    'returned_on' => $status === 'completed' ? $this->today()->toDateString() : null,
                ]);
            }

            $this->audit->record('offboarding.task_updated', $task, new: ['status' => $status]);

            return $task;
        });
    }

    /** @param array<string, mixed> $interview */
    public function recordInterview(User $actor, Offboarding $offboarding, array $interview): Offboarding
    {
        $this->ensureOpen($offboarding, 'exit_interview');
        $offboarding->forceFill(['exit_interview' => [...$interview, 'recorded_by' => $actor->name, 'recorded_at' => now()->toIso8601String()]])->save();
        $this->audit->record('offboarding.interview_recorded', $offboarding);

        return $offboarding;
    }

    /** @param array{exit_type?: string, notice_given_on?: ?string, last_working_day?: string, reason?: ?string} $data */
    public function update(Offboarding $offboarding, array $data): Offboarding
    {
        $this->ensureOpen($offboarding, 'last_working_day');
        $old = $offboarding->only(array_keys($data));
        $offboarding->fill($data)->save();
        $this->audit->record('offboarding.updated', $offboarding, $old, $data);

        return $offboarding;
    }

    /** Ends the employment once the clearance is done and the last day has come. */
    public function complete(User $actor, Offboarding $offboarding, bool $deactivateAccount): Offboarding
    {
        return DB::transaction(function () use ($actor, $offboarding, $deactivateAccount) {
            $offboarding = Offboarding::lockForUpdate()->with('employee')->findOrFail($offboarding->id);
            $this->ensureOpen($offboarding, 'offboarding');

            if ($offboarding->employee->isOwnedBy($actor)) {
                $this->fail('offboarding', 'Someone else in HR must complete your own exit.');
            }

            if ($offboarding->last_working_day->gt($this->today())) {
                $this->fail('offboarding', 'The exit can be completed on or after the last working day.');
            }

            $open = $offboarding->tasks()->where('status', 'pending')->count();

            if ($open > 0) {
                $this->fail('offboarding', "{$open} clearance ".($open === 1 ? 'task is' : 'tasks are').' still open.');
            }

            $this->employees->changeStatus(
                $actor, $offboarding->employee, $offboarding->exit_type,
                $offboarding->last_working_day->toDateString(),
                $offboarding->reason ?: 'Exit completed ('.$offboarding->reference().')',
                $deactivateAccount,
            );

            $offboarding->forceFill(['status' => 'completed', 'completed_by' => $actor->id, 'completed_at' => now()])->save();
            $this->audit->record('offboarding.completed', $offboarding);

            return $offboarding;
        });
    }

    public function cancel(User $actor, Offboarding $offboarding, string $reason): Offboarding
    {
        $this->ensureOpen($offboarding, 'offboarding');
        $offboarding->forceFill(['status' => 'cancelled'])->save();
        $this->audit->record('offboarding.cancelled', $offboarding, new: ['reason' => $reason]);
        $offboarding->load('employee.user', 'employee.manager.user');
        $this->notifier->send([$offboarding->employee->user, $offboarding->employee->manager?->user], new AppNotification(
            'offboarding', 'Exit withdrawn', "The exit for {$offboarding->employee->full_name} has been withdrawn.",
            '/offboarding/'.$offboarding->reference(),
        ));

        return $offboarding;
    }

    /**
     * Leave the person still has, for the final settlement.
     *
     * @return list<array{type: string, available: float}>
     */
    public function leaveOutstanding(Offboarding $offboarding): array
    {
        $year = $this->calendar->yearOf(CarbonImmutable::parse($offboarding->last_working_day->toDateString()));

        return collect($this->balances->syncAll($offboarding->employee, $year))
            ->filter(fn ($b) => $b->is_limited)
            ->map(fn ($b) => ['type' => $b->leaveType->name, 'available' => $b->available()])
            ->values()->all();
    }

    private function notifyStart(Offboarding $offboarding, bool $self): void
    {
        $employee = $offboarding->employee;
        $link = '/offboarding/'.$offboarding->reference();
        $date = $offboarding->last_working_day->format('j M Y');

        $hr = User::permission(PermissionName::OffboardingManage->value)->get();
        $this->notifier->send([...$hr, $employee->manager?->user, $employee->department->head?->user], new AppNotification(
            'offboarding',
            $self ? 'Resignation received' : 'Exit started',
            "{$employee->full_name} leaves on {$date}. Handover and clearance tasks are waiting.",
            $link,
        ));

        if (! $self) {
            $this->notifier->send([$employee->user], new AppNotification(
                'offboarding', 'Your exit checklist', "Your last working day is recorded as {$date}. Please complete your handover tasks.", $link,
            ));
        }
    }

    private function ensureOpen(Offboarding $offboarding, string $field): void
    {
        if ($offboarding->status !== 'in_progress') {
            $this->fail($field, 'This exit is already '.($offboarding->status === 'completed' ? 'completed.' : 'withdrawn.'));
        }
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => [$message]]);
    }

    /** @return list<string> */
    public static function exitTypes(): array
    {
        return array_map(fn (EmploymentStatus $s) => $s->value, Offboarding::EXIT_TYPES);
    }
}
