<?php

namespace App\Services\Leave;

use App\Enums\LeaveEntry;
use App\Enums\LeaveStatus;
use App\Enums\PermissionName;
use App\Models\Employee;
use App\Models\LeaveApplication;
use App\Models\LeaveBalance;
use App\Models\LeavePolicy;
use App\Models\LeaveType;
use App\Models\User;
use App\Services\AuditLogger;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Days are reserved when an application is submitted, deducted at final
 * approval, and released or restored on rejection or cancellation.
 */
class LeaveService
{
    public function __construct(
        private readonly LeaveCalendar $calendar,
        private readonly PolicyResolver $policies,
        private readonly BalanceService $balances,
        private readonly LeaveLedger $ledger,
        private readonly ApproverResolver $approvers,
        private readonly LeaveNotifier $notifier,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * What an application would involve, without saving it.
     *
     * @return array{days: float, available: float|null, steps: list<string>, requires_attachment: bool, problems: list<string>}
     */
    public function preview(
        Employee $employee,
        int $typeId,
        string $start,
        string $end,
        bool $startsMidday = false,
        bool $endsMidday = false,
        bool $waiveNotice = false,
    ): array {
        $type = LeaveType::findOrFail($typeId);
        $application = new LeaveApplication([
            'leave_type_id' => $typeId, 'start_date' => $start, 'end_date' => $end,
            'starts_midday' => $startsMidday, 'ends_midday' => $endsMidday,
        ]);
        $application->employee_id = $employee->id;

        // Balances may be created while checking; nothing here should persist.
        DB::beginTransaction();

        try {
            [$errors, $policy, $days, $balance] = $this->assess($employee, $type, $application, $waiveNotice);

            return [
                'days' => $days,
                'available' => $balance?->is_limited ? $balance->available() : null,
                'steps' => $policy?->steps->map(fn ($s) => $s->approver_type->label())->all() ?? [],
                'requires_attachment' => $type->requires_attachment,
                'problems' => array_values(array_unique(array_merge(...array_values($errors) ?: [[]]))),
            ];
        } finally {
            DB::rollBack();
        }
    }

    public function saveDraft(User $actor, Employee $employee, LeaveApplication $application, array $data, ?UploadedFile $file): LeaveApplication
    {
        return $this->withFile($employee, $file, function (?array $stored) use ($actor, $employee, $application, $data) {
            if ($application->exists) {
                $application = $this->lock($application);
                $this->expect($application, [LeaveStatus::Draft], 'Only a draft can be edited.');
            }

            $application->fill($data);

            // Entered by HR for someone else: recorded, so the notice period is waived and they cannot decide it.
            if (! $application->exists && $employee->user_id !== $actor->id) {
                $application->forceFill(['applied_by' => $actor->id]);
            }

            $application->forceFill(['employee_id' => $employee->id, ...($stored ?? [])])->save();
            $this->audit->record('leave.draft_saved', $application, actor: $actor);

            return $application;
        });
    }

    public function submit(User $actor, LeaveApplication $application): LeaveApplication
    {
        return DB::transaction(function () use ($actor, $application) {
            $employee = $this->lockEmployee($application->employee_id);
            $application = $this->lock($application);
            $this->expect($application, [LeaveStatus::Draft], 'This application has already been submitted.');

            $type = LeaveType::findOrFail($application->leave_type_id);
            [$errors, $policy, $days, $balance] = $this->assess($employee, $type, $application,
                waiveNotice: $application->applied_by !== null);

            if ($type->requires_attachment && $application->attachment_path === null) {
                $errors['attachment'][] = "{$type->name} requires a supporting document.";
            }

            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }

            $application->forceFill([
                'leave_policy_id' => $policy->id,
                'days' => $days,
                'status' => LeaveStatus::Pending,
                'current_step' => $policy->steps->first()->sequence,
                'submitted_at' => now(),
            ])->save();

            // The workflow is copied so later policy edits leave this application alone.
            foreach ($policy->steps as $step) {
                $application->approvals()->create([
                    'sequence' => $step->sequence, 'approver_type' => $step->approver_type,
                ]);
            }

            $this->ledger->post($balance, LeaveEntry::Reserve, $days, 'Application submitted', $actor->id, $application->id);
            $this->audit->record('leave.submitted', $application, actor: $actor);

            $application->load('employee.user', 'leaveType');
            $this->notifier->submitted($application);
            $this->notifier->reviewRequired($application);

            return $application;
        }, attempts: 3);
    }

    public function approve(User $actor, LeaveApplication $application, ?string $comment): LeaveApplication
    {
        return DB::transaction(function () use ($actor, $application, $comment) {
            [$application, $actingAs] = $this->openFor($actor, $application);

            // Re-checked here in case other leave was approved meanwhile.
            if ($this->overlapping($application, [LeaveStatus::Approved->value])) {
                $this->fail('These dates overlap leave that is already approved.');
            }

            $this->decide($application, $actor, 'approved', $actingAs, $comment);
            $next = $application->approvals()->where('sequence', '>', $application->current_step)->first();

            if ($next) {
                $application->forceFill(['status' => LeaveStatus::UnderReview, 'current_step' => $next->sequence])->save();
                $this->notifier->reviewRequired($application->load('employee.user', 'leaveType'));
            } else {
                $balance = $this->balanceFor($application);
                $this->ledger->post($balance, LeaveEntry::Release, -$application->days, 'Application approved', $actor->id, $application->id);
                $this->ledger->post($balance, LeaveEntry::Deduct, $application->days, 'Leave approved', $actor->id, $application->id);
                $application->forceFill([
                    'status' => LeaveStatus::Approved, 'current_step' => null, 'decided_at' => now(),
                ])->save();
                $this->notifier->approved($application->load('employee.user', 'leaveType'));
            }

            $this->audit->record('leave.approved', $application, actor: $actor);

            return $application;
        }, attempts: 3);
    }

    public function reject(User $actor, LeaveApplication $application, string $comment): LeaveApplication
    {
        return DB::transaction(function () use ($actor, $application, $comment) {
            [$application, $actingAs] = $this->openFor($actor, $application);
            $this->decide($application, $actor, 'rejected', $actingAs, $comment);
            $application->approvals()->where('decision', 'pending')->update(['decision' => 'skipped']);

            $this->ledger->post($this->balanceFor($application), LeaveEntry::Release, -$application->days,
                'Application rejected', $actor->id, $application->id);
            $application->forceFill([
                'status' => LeaveStatus::Rejected, 'current_step' => null, 'decided_at' => now(),
            ])->save();

            $this->audit->record('leave.rejected', $application, actor: $actor);
            $this->notifier->rejected($application->load('employee.user', 'leaveType'));

            return $application;
        }, attempts: 3);
    }

    /** Whether the user may cancel it as things stand. */
    public function mayCancel(User $actor, LeaveApplication $application): bool
    {
        $status = $application->status;

        if (! $status->isOpen() && $status !== LeaveStatus::Approved) {
            return false;
        }

        if ($application->isOwnedBy($actor)) {
            // Approved leave that has started can only be cancelled by HR.
            return $status->isOpen()
                || $application->start_date->toDateString() > $this->calendar->today()->toDateString();
        }

        // Whoever entered it for someone else may withdraw it until it is decided.
        if ($status->isOpen() && $application->wasEnteredBy($actor)) {
            return true;
        }

        return $actor->can(PermissionName::LeaveOverride->value);
    }

    public function cancel(User $actor, LeaveApplication $application, string $reason): LeaveApplication
    {
        return DB::transaction(function () use ($actor, $application, $reason) {
            $this->lockEmployee($application->employee_id);
            $application = $this->lock($application);

            if (! $this->mayCancel($actor, $application)) {
                $this->fail('This leave can no longer be cancelled by you.');
            }

            $this->release($actor, $application, $reason);

            if (! $application->isOwnedBy($actor)) {
                $this->notifier->cancelledByOther($application->load('employee.user', 'leaveType'));
            }

            return $application;
        }, attempts: 3);
    }

    /** Whether the user may recall the applicant from this leave as things stand. */
    public function mayRecall(User $actor, LeaveApplication $application): bool
    {
        $today = $this->calendar->today()->toDateString();

        // Only leave under way: leave not yet started is cancelled instead.
        return $application->status === LeaveStatus::Approved
            && ! $application->isOwnedBy($actor)
            && $application->start_date->toDateString() <= $today
            && $application->end_date->toDateString() >= $today
            && $actor->canAny([PermissionName::LeaveApproveHr->value, PermissionName::LeaveOverride->value]);
    }

    /**
     * Ends approved leave early. The leave stays approved but now stops where
     * the employee returns to work, and the unused days go back to the balance.
     */
    public function recall(User $actor, LeaveApplication $application, string $returnOn, bool $returnsMidday, string $reason): LeaveApplication
    {
        return DB::transaction(function () use ($actor, $application, $returnOn, $returnsMidday, $reason) {
            $this->lockEmployee($application->employee_id);
            $application = $this->lock($application);

            if (! $this->mayRecall($actor, $application)) {
                $this->fail('This leave can no longer be recalled by you.');
            }

            $back = CarbonImmutable::parse($returnOn);
            $start = CarbonImmutable::parse($application->start_date->toDateString());
            $policy = $application->policy;

            if ($back->lt($this->calendar->today())) {
                $this->refuseReturn('The return date cannot be in the past.');
            }

            if ($back->lt($start) || $back->gt(CarbonImmutable::parse($application->end_date->toDateString()))) {
                $this->refuseReturn('The return date must fall within the leave.');
            }

            if ($returnsMidday && ! $policy->allows_half_days) {
                $this->refuseReturn('Half days are not allowed for this leave.');
            }

            if ($returnsMidday && $this->calendar->countDays($back, $back, $policy) === 0.0) {
                $this->refuseReturn('That is not a leave day, so a return at midday changes nothing.');
            }

            // Returning at midday keeps that morning as leave.
            $end = $returnsMidday ? $back : $back->subDay();

            if ($end->lt($start) || ($returnsMidday && $application->starts_midday && $back->equalTo($start))) {
                $this->refuseReturn('No leave would remain. Cancel the leave instead.');
            }

            $endsMidday = $returnsMidday;
            // Never charges more than was approved, even if the calendar has changed since.
            $days = min($application->days,
                $this->calendar->countDays($start, $end, $policy, (bool) $application->starts_midday, $endsMidday));
            $restored = round($application->days - $days, 2);

            if ($restored <= 0.0) {
                $this->refuseReturn('Returning then would give back no leave days.');
            }

            $this->ledger->post($this->balanceFor($application), LeaveEntry::Restore, -$restored,
                'Recalled from leave', $actor->id, $application->id);

            // The first recall keeps what was originally approved.
            if ($application->original_end_date === null) {
                $application->forceFill([
                    'original_end_date' => $application->end_date->toDateString(),
                    'original_ends_midday' => $application->ends_midday,
                    'original_days' => $application->days,
                ]);
            }

            $old = ['end_date' => $application->end_date->toDateString(), 'days' => $application->days];
            $application->forceFill([
                'end_date' => $end->toDateString(), 'ends_midday' => $endsMidday, 'days' => $days,
                'recalled_at' => now(), 'recalled_by' => $actor->id, 'recall_reason' => $reason,
            ])->save();

            $this->audit->record('leave.recalled', $application, old: $old,
                new: ['end_date' => $end->toDateString(), 'days' => $days, 'reason' => $reason], actor: $actor);
            $this->notifier->recalled($application->load('employee.user', 'leaveType'), $back, $returnsMidday, $restored);

            return $application;
        }, attempts: 3);
    }

    /** Whether the user may change the dates of this leave as things stand. */
    public function mayAmend(User $actor, LeaveApplication $application): bool
    {
        // Recalled leave already had its end moved; it is cancelled or recalled again instead.
        return ($application->status->isOpen() || $application->status === LeaveStatus::Approved)
            && $application->recalled_at === null
            && ! $application->isOwnedBy($actor)
            && $actor->can(PermissionName::LeaveAmend->value);
    }

    /**
     * Changes the dates of pending or approved leave. Approvals already given
     * stand; the days are counted again under the same policy and the balance
     * follows. The notice period does not apply, every other rule does.
     *
     * @param  array{start_date: string, end_date: string, starts_midday: bool, ends_midday: bool}  $dates
     */
    public function amend(User $actor, LeaveApplication $application, array $dates, string $reason): LeaveApplication
    {
        return DB::transaction(function () use ($actor, $application, $dates, $reason) {
            $employee = $this->lockEmployee($application->employee_id);
            $application = $this->lock($application);

            if (! $this->mayAmend($actor, $application)) {
                $this->fail('The dates of this leave can no longer be changed by you.');
            }

            $old = [
                'start_date' => $application->start_date->toDateString(), 'end_date' => $application->end_date->toDateString(),
                'starts_midday' => (bool) $application->starts_midday, 'ends_midday' => (bool) $application->ends_midday,
                'days' => $application->days,
            ];
            $year = $this->calendar->yearOf(CarbonImmutable::parse($old['start_date']));

            if ($this->calendar->yearOf(CarbonImmutable::parse($dates['start_date'])) !== $year) {
                throw ValidationException::withMessages([
                    'start_date' => ['The new dates must stay in the same leave year. Cancel it and apply again instead.'],
                ]);
            }

            if (array_diff_assoc(array_intersect_key($dates, $old), $old) === []) {
                $this->fail('The dates are unchanged.');
            }

            $application->fill($dates);
            $type = LeaveType::findOrFail($application->leave_type_id);
            [$errors, , $days, $balance] = $this->assess($employee, $type, $application,
                waiveNotice: true, fixedPolicy: $application->policy, credit: $application->days);

            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }

            $change = round($days - $old['days'], 2);
            $approved = $application->status === LeaveStatus::Approved;
            $entry = match (true) {
                $approved && $change > 0 => LeaveEntry::Deduct,
                $approved => LeaveEntry::Restore,
                $change > 0 => LeaveEntry::Reserve,
                default => LeaveEntry::Release,
            };
            $this->ledger->post($balance, $entry, $change, 'Dates changed by HR', $actor->id, $application->id);

            $application->forceFill([
                'days' => $days, 'amended_at' => now(), 'amended_by' => $actor->id, 'amend_reason' => $reason,
            ])->save();

            $new = [...array_intersect_key($dates, $old), 'days' => $days, 'reason' => $reason];
            $this->audit->record('leave.amended', $application, old: $old, new: $new, actor: $actor);
            $this->notifier->amended($application->load('employee.user', 'leaveType'), $old['days']);

            return $application;
        }, attempts: 3);
    }

    /** Withdraws everything still waiting when someone leaves the organisation. */
    public function cancelOpenFor(User $actor, Employee $employee): void
    {
        LeaveApplication::query()
            ->where('employee_id', $employee->id)
            ->whereIn('status', LeaveStatus::openValues())
            ->lockForUpdate()->get()
            ->each(fn (LeaveApplication $a) => $this->release($actor, $a, 'Employment ended'));
    }

    public function deleteDraft(LeaveApplication $application): void
    {
        DB::transaction(function () use ($application) {
            $application = $this->lock($application);
            $this->expect($application, [LeaveStatus::Draft], 'Only a draft can be deleted.');
            $application->delete();
        });
    }

    private function release(User $actor, LeaveApplication $application, string $reason): void
    {
        $balance = $this->balanceFor($application);
        $application->status === LeaveStatus::Approved
            ? $this->ledger->post($balance, LeaveEntry::Restore, -$application->days, 'Approved leave cancelled', $actor->id, $application->id)
            : $this->ledger->post($balance, LeaveEntry::Release, -$application->days, 'Application cancelled', $actor->id, $application->id);

        $application->approvals()->where('decision', 'pending')->update(['decision' => 'skipped']);
        $application->forceFill([
            'status' => LeaveStatus::Cancelled, 'current_step' => null, 'cancelled_at' => now(),
            'cancelled_by' => $actor->id, 'cancel_reason' => $reason,
        ])->save();
        $this->audit->record('leave.cancelled', $application, actor: $actor);
    }

    /**
     * Applies every rule to a prospective application.
     *
     * @return array{0: array<string, list<string>>, 1: LeavePolicy|null, 2: float, 3: LeaveBalance|null}
     */
    private function assess(
        Employee $employee,
        LeaveType $type,
        LeaveApplication $application,
        bool $waiveNotice = false,
        // When changing dates: the policy already applied, and the days the application already holds.
        ?LeavePolicy $fixedPolicy = null,
        float $credit = 0.0,
    ): array {
        $errors = [];
        $start = CarbonImmutable::parse($application->start_date->toDateString());
        $end = CarbonImmutable::parse($application->end_date->toDateString());
        $today = $this->calendar->today();

        if (! $employee->employment_status->isCurrent()) {
            $errors['employee'][] = 'Only current employees can apply for leave.';
        }

        if (! $type->is_active && ! $fixedPolicy) {
            $errors['leave_type_id'][] = 'This leave type is no longer in use.';
        }

        if ($end->lt($start)) {
            $errors['end_date'][] = 'The end date cannot be before the start date.';

            return [$errors, null, 0.0, null];
        }

        if ($start->lt(CarbonImmutable::parse($employee->joined_on->toDateString()))) {
            $errors['start_date'][] = 'Leave cannot start before the date of joining.';
        }

        $year = $this->calendar->yearOf($start);

        // Also bounds the day-by-day count below.
        if ($this->calendar->yearOf($end) !== $year) {
            $errors['end_date'][] = 'Leave cannot cross into a new leave year. Submit one application for each year.';

            return [$errors, null, 0.0, null];
        }

        $policy = $fixedPolicy ?? $this->policies->resolve($employee, $type->id, $start);

        if (! $policy || (! $fixedPolicy && $policy->steps->isEmpty())) {
            $errors['leave_type_id'][] = 'No leave policy covers you for this type and date.';

            return [$errors, null, 0.0, null];
        }

        $startsMidday = (bool) $application->starts_midday;
        $endsMidday = (bool) $application->ends_midday;
        $days = $this->calendar->countDays($start, $end, $policy, $startsMidday, $endsMidday);

        if (($startsMidday || $endsMidday) && ! $policy->allows_half_days) {
            $errors['start_date'][] = 'Half days are not allowed for this leave.';
        }

        if ($startsMidday && $endsMidday && $start->equalTo($end)) {
            $errors['end_date'][] = 'For half a day, choose either the morning or the afternoon.';
        }

        if ($startsMidday && $this->calendar->countDays($start, $start, $policy) === 0.0) {
            $errors['start_date'][] = 'The first day is not a leave day, so it cannot be a half day.';
        }

        if ($endsMidday && $this->calendar->countDays($end, $end, $policy) === 0.0) {
            $errors['end_date'][] = 'The last day is not a leave day, so it cannot be a half day.';
        }

        if ($days <= 0.0) {
            $errors['start_date'][] = 'The selected dates contain no leave days.';
        }

        if ($policy->max_consecutive_days !== null && $days > $policy->max_consecutive_days) {
            $errors['end_date'][] = "At most {$policy->max_consecutive_days} days may be taken at once.";
        }

        if (! $waiveNotice && $policy->min_notice_days > 0 && $start->lt($today->addDays($policy->min_notice_days))) {
            $errors['start_date'][] = "This leave needs {$policy->min_notice_days} days' notice.";
        }

        if ($this->overlapping($application, LeaveStatus::blockingValues())) {
            $errors['start_date'][] = 'These dates overlap another application of yours.';
        }

        $balance = $this->balances->sync($employee, $type->id, $year);

        if (! $balance) {
            $errors['leave_type_id'][] = 'No balance is available for this leave type.';
        } elseif ($balance->is_limited && $days > round($balance->available() + $credit, 2)) {
            $available = round($balance->available() + $credit, 2);
            $errors['end_date'][] = "Only {$available} day(s) are available; this needs {$days}.";
        }

        return [$errors, $policy, $days, $balance];
    }

    private function overlapping(LeaveApplication $application, array $statuses): bool
    {
        return LeaveApplication::query()
            ->where('employee_id', $application->employee_id)
            ->when($application->exists, fn ($q) => $q->whereKeyNot($application->id))
            ->whereIn('status', $statuses)
            ->whereDate('start_date', '<=', $application->end_date->toDateString())
            ->whereDate('end_date', '>=', $application->start_date->toDateString())
            ->lockForUpdate()
            ->get()
            ->contains(fn (LeaveApplication $other) => $application->sharesTimeWith($other));
    }

    /** @return array{0: LeaveApplication, 1: string} */
    private function openFor(User $actor, LeaveApplication $application): array
    {
        $this->lockEmployee($application->employee_id);
        $application = $this->lock($application);

        if (! $application->status->isOpen()) {
            $this->fail('This application is no longer awaiting a decision.');
        }

        $as = $this->approvers->actingAs($application->load('approvals', 'employee'), $actor);
        abort_if($as === null, 403);

        return [$application, $as];
    }

    private function decide(LeaveApplication $application, User $actor, string $decision, string $as, ?string $comment): void
    {
        $application->approvals()->where('sequence', $application->current_step)->firstOrFail()->update([
            'decision' => $decision, 'decided_by' => $actor->id, 'acted_as' => $as,
            'comment' => $comment, 'decided_at' => now(),
        ]);
    }

    private function balanceFor(LeaveApplication $application): LeaveBalance
    {
        return LeaveBalance::query()->where([
            'employee_id' => $application->employee_id,
            'leave_type_id' => $application->leave_type_id,
            'leave_year' => $this->calendar->yearOf(CarbonImmutable::parse($application->start_date->toDateString())),
        ])->lockForUpdate()->firstOrFail();
    }

    private function lockEmployee(int $id): Employee
    {
        return Employee::withTrashed()->lockForUpdate()->findOrFail($id);
    }

    private function lock(LeaveApplication $application): LeaveApplication
    {
        return LeaveApplication::query()->lockForUpdate()->findOrFail($application->id);
    }

    /** @param list<LeaveStatus> $statuses */
    private function expect(LeaveApplication $application, array $statuses, string $message): void
    {
        if (! in_array($application->status, $statuses, true)) {
            $this->fail($message);
        }
    }

    private function refuseReturn(string $message): never
    {
        throw ValidationException::withMessages(['return_date' => [$message]]);
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['application' => [$message]]);
    }

    /** Stores an upload privately, removing it again if saving fails. */
    private function withFile(Employee $employee, ?UploadedFile $file, callable $save): LeaveApplication
    {
        $disk = Storage::disk(config('hris.documents.disk'));
        $stored = null;

        if ($file) {
            $name = Str::uuid().'.'.Str::lower($file->getClientOriginalExtension());
            $path = $file->storeAs("leave-attachments/{$employee->id}", $name, config('hris.documents.disk'));
            throw_if($path === false, \RuntimeException::class, 'The attachment could not be stored.');
            $stored = [
                'attachment_path' => $path,
                'attachment_name' => Str::limit(basename($file->getClientOriginalName()), 200, ''),
            ];
        }

        try {
            return DB::transaction(fn () => $save($stored));
        } catch (Throwable $e) {
            if ($stored) {
                $disk->delete($stored['attachment_path']);
            }

            throw $e;
        }
    }
}
