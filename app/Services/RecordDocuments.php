<?php

namespace App\Services;

use App\Enums\LeaveStatus;
use App\Models\Employee;
use App\Models\EmploymentHistory;
use App\Models\LeaveApplication;
use App\Models\LeaveBalance;
use App\Models\PerformanceObjective;
use App\Models\PerformanceReview;
use App\Models\User;
use App\Services\Leave\BalanceService;
use App\Services\Leave\LeaveCalendar;
use App\Support\Export\Document;
use App\Support\Export\Section;

/** The documents about one person. The caller has already decided who may have them. */
class RecordDocuments
{
    public function __construct(private readonly BalanceService $balances, private readonly LeaveCalendar $calendar) {}

    /** Holds what the record screen shows this reader, and no more. */
    public function employment(User $reader, Employee $e): Document
    {
        $e->loadMissing('department', 'designation', 'manager');
        $date = fn ($value) => $value?->format('Y-m-d');
        $sections = [Section::facts('Employment', [
            'Employee number' => $e->employee_number,
            'Name' => $e->full_name,
            'Department' => $e->department->name,
            'Designation' => $e->designation->title,
            'Employment type' => $e->employment_type->label(),
            'Status' => $e->employment_status->label(),
            'Joined' => $date($e->joined_on),
            'Supervisor' => $e->manager?->full_name,
            'Work location' => $e->work_location,
            'Contract start' => $date($e->contract_start_on),
            'Contract end' => $date($e->contract_end_on),
            'Probation' => $e->probation_status->label(),
            'Probation ends' => $date($e->probation_end_on),
        ])];

        if ($reader->can('viewSensitive', $e)) {
            $sections[] = Section::facts('Personal details', [
                'Date of birth' => $date($e->date_of_birth),
                'Gender' => $e->gender ? ucfirst($e->gender) : null,
                'Nationality' => $e->nationality,
                'National ID or passport' => $e->national_id_number,
                'KRA PIN' => $e->kra_pin,
                'Personal email' => $e->personal_email,
                'Personal phone' => $e->personal_phone,
                'Residential address' => $e->residential_address,
            ]);
            $sections[] = Section::table(
                'Emergency contacts',
                ['name' => 'Name', 'relationship' => 'Relationship', 'phone' => 'Phone'],
                $e->emergencyContacts->map->only(['name', 'relationship', 'phone'])->all(),
            );
            $sections[] = Section::table(
                'Next of kin',
                ['full_name' => 'Name', 'relationship' => 'Relationship', 'phone' => 'Phone', 'email' => 'Email', 'address' => 'Address'],
                $e->nextOfKin->map->only(['full_name', 'relationship', 'phone', 'email', 'address'])->all(),
            );
        }

        if ($reader->can('viewHistory', $e)) {
            $sections[] = Section::table(
                'Employment history',
                ['date' => 'Effective', 'event' => 'Event', 'details' => 'Details', 'reason' => 'Reason'],
                $e->histories()->orderByDesc('effective_on')->orderByDesc('id')->get()
                    ->map(fn (EmploymentHistory $h) => [
                        'date' => $h->effective_on->format('Y-m-d'),
                        'event' => ucfirst(str_replace('_', ' ', $h->change_type)),
                        'details' => $this->changes($h),
                        'reason' => $h->reason,
                    ])->all(),
            );
        }

        return new Document('Employment record', $sections, $reader->name, $this->about($e));
    }

    public function leaveStatement(User $reader, Employee $e, ?int $year): Document
    {
        $current = $this->calendar->yearOf($this->calendar->today());
        $year ??= $current;

        // As on screen: only the current and next year are worked out.
        $balances = $year === $current || $year === $current + 1
            ? collect($this->balances->syncAll($e, $year))
            : LeaveBalance::with('leaveType')->where('employee_id', $e->id)->where('leave_year', $year)->get();

        $applications = LeaveApplication::query()->with('leaveType')
            ->where('employee_id', $e->id)
            ->where('status', '!=', LeaveStatus::Draft->value)
            ->whereDate('end_date', '>=', $this->calendar->yearStart($year)->toDateString())
            ->whereDate('start_date', '<=', $this->calendar->yearEnd($year)->toDateString())
            ->orderBy('start_date')->orderBy('id')->get();

        return new Document('Leave statement', [
            Section::table('Balances', [
                'type' => 'Leave type', 'entitled' => 'Entitled', 'carried' => 'Carried over', 'adjusted' => 'Adjusted',
                'used' => 'Used', 'pending' => 'Pending', 'available' => 'Available',
            ], $balances->map(fn (LeaveBalance $b) => [
                'type' => $b->leaveType->name, 'entitled' => $b->entitled, 'carried' => $b->carried_over,
                'adjusted' => $b->adjusted, 'used' => $b->used, 'pending' => $b->pending,
                'available' => $b->is_limited ? $b->available() : 'No limit',
            ])->values()->all()),
            Section::table('Applications', [
                'type' => 'Leave type', 'start' => 'First day', 'end' => 'Last day', 'days' => 'Days', 'status' => 'Status',
            ], $applications->map(fn (LeaveApplication $a) => [
                'type' => $a->leaveType->name, 'start' => $a->start_date->format('Y-m-d').($a->starts_midday ? ' (midday)' : ''),
                'end' => $a->end_date->format('Y-m-d').($a->ends_midday ? ' (midday)' : ''), 'days' => $a->days, 'status' => $a->status->label(),
            ])->all()),
        ], $reader->name, [...$this->about($e), 'Leave year' => (string) $year]);
    }

    /** One application, with its approval trail. */
    public function leaveApplication(User $reader, LeaveApplication $a): Document
    {
        $a->loadMissing('leaveType', 'employee.department', 'approvals.decider', 'recaller');
        $zone = config('app.org_timezone');
        $time = fn ($at) => $at?->timezone($zone)->format('Y-m-d H:i');

        $sections = [Section::facts('Application', [
            'Reference' => (string) $a->reference(),
            'Leave type' => $a->leaveType->name,
            'First day' => $a->start_date->format('Y-m-d').($a->starts_midday ? ' (from midday)' : ''),
            'Last day' => $a->end_date->format('Y-m-d').($a->ends_midday ? ' (until midday)' : ''),
            'Leave days' => (string) $a->days,
            'Status' => $a->status->label(),
            'Reason' => $a->reason ?: 'None given',
            'Supporting document' => $a->attachment_name ? 'Attached' : 'None',
            'Submitted' => $time($a->submitted_at),
            'Cancelled because' => $a->cancel_reason,
        ])];

        if ($a->recalled_at) {
            $sections[] = Section::facts('Recall', [
                'Recalled' => $time($a->recalled_at),
                'By' => $a->recaller?->name,
                'Reason' => $a->recall_reason,
                'Originally ended' => $a->original_end_date?->format('Y-m-d'),
                'Original days' => (string) $a->original_days,
            ]);
        }

        $outcomes = ['pending' => 'Waiting', 'approved' => 'Approved', 'rejected' => 'Rejected', 'skipped' => 'Not needed'];
        $sections[] = Section::table('Approval', [
            'step' => 'Step', 'outcome' => 'Outcome', 'by' => 'Decided by', 'at' => 'Date', 'comment' => 'Comment',
        ], $a->approvals->map(fn ($step) => [
            'step' => $step->approver_type->label(),
            'outcome' => $outcomes[$step->decision] ?? ucfirst((string) $step->decision),
            'by' => $step->decider
                ? $step->decider->name.($step->acted_as && $step->acted_as !== 'assigned' ? " ({$step->acted_as})" : '')
                : null,
            'at' => $time($step->decided_at),
            'comment' => $step->comment,
        ])->all());
        $sections[] = Section::signatures(['Employee', 'Supervisor', 'HR']);

        return new Document('Leave application', $sections, $reader->name, $this->about($a->employee));
    }

    /** A completed review only, when every part of it is open to everyone who may read it. */
    public function appraisal(User $reader, PerformanceReview $r): Document
    {
        $r->loadMissing('cycle', 'employee.department', 'objectives');
        $scale = collect($r->cycle->scale)->map(fn (array $l) => ['value' => $l['value'], 'label' => $l['label']])->all();

        return new Document('Performance appraisal', [
            Section::facts('Result', [
                'Review period' => $r->cycle->starts_on->format('Y-m-d').' to '.$r->cycle->ends_on->format('Y-m-d'),
                'Self score' => $r->self_score,
                'Supervisor score' => $r->supervisor_score,
                'Final score' => $r->final_score,
                'Final rating' => $r->final_rating,
                'Finalised' => $r->finalised_at?->timezone(config('app.org_timezone'))->format('Y-m-d'),
            ]),
            Section::table('Objectives and KPIs', [
                'title' => 'Title', 'weight' => 'Weight %', 'result' => 'Result', 'self' => 'Self rating',
                'self_comment' => 'Self comment', 'supervisor' => 'Supervisor rating', 'supervisor_comment' => 'Supervisor comment',
            ], $r->objectives->map(fn (PerformanceObjective $o) => [
                'title' => $o->title, 'weight' => $o->weight, 'result' => $o->result,
                'self' => $o->self_rating, 'self_comment' => $o->self_comment,
                'supervisor' => $o->supervisor_rating, 'supervisor_comment' => $o->supervisor_comment,
            ])->all()),
            Section::table('Rating scale', ['value' => 'Rating', 'label' => 'Meaning'], $scale),
            Section::text('Self-assessment', $r->self_summary),
            Section::text('Supervisor assessment', $r->supervisor_summary),
            Section::text('Department head review', $r->head_comment),
            Section::text('HR comment', $r->hr_comment),
            Section::signatures(['Employee', 'Supervisor', 'HR']),
        ], $reader->name, [...$this->about($r->employee), 'Cycle' => $r->cycle->name]);
    }

    /** @return array<string, string> */
    private function about(Employee $e): array
    {
        return ['Employee' => "{$e->full_name} ({$e->employee_number})", 'Department' => $e->department->name];
    }

    private function changes(EmploymentHistory $h): string
    {
        return collect($h->getAttribute('changes') ?? [])->map(function (array $change, string $field) use ($h) {
            $to = $change['to'] ?? 'none';

            return $h->change_type === 'hired' ? "{$field}: {$to}" : "{$field}: ".($change['from'] ?? 'none')." to {$to}";
        })->join('; ');
    }
}
