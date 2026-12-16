<?php

namespace App\Services;

use App\Enums\EmploymentStatus;
use App\Enums\LeaveStatus;
use App\Enums\PermissionName as P;
use App\Enums\ReviewStage;
use App\Models\AuditLog;
use App\Models\Contract;
use App\Models\Department;
use App\Models\EmployeeDocument;
use App\Models\PerformanceCycle;
use App\Models\Employee;
use App\Models\HrRequest;
use App\Models\JobApplication;
use App\Models\LeaveApplication;
use App\Models\LeaveBalance;
use App\Models\Offboarding;
use App\Models\Onboarding;
use App\Models\PerformanceReview;
use App\Models\ProfileChangeRequest;
use App\Models\User;
use App\Services\Leave\LeaveCalendar;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Every report is a scoped query plus a row shape, so the screen and the export
 * always show exactly the same records.
 */
class ReportService
{
    /** name => [title, any of these permissions, filters offered] */
    private const REPORTS = [
        'employees' => ['Employees', [P::EmployeesViewAll, P::EmployeesViewDepartment, P::EmployeesViewTeam], ['department', 'status']],
        'leave-applications' => ['Leave applications', [P::LeaveViewAll, P::LeaveApproveAssigned], ['department', 'status', 'dates']],
        'leave-balances' => ['Leave balances', [P::LeaveViewAll, P::LeaveApproveAssigned], ['department', 'year']],
        'contracts' => ['Contracts', [P::ContractsView, P::ContractsRecommend], ['department', 'status']],
        'recruitment' => ['Job applications', [P::RecruitmentView], ['department', 'status', 'dates']],
        'onboarding' => ['Onboarding progress', [P::OnboardingView], ['department', 'status']],
        'exits' => ['Exits and clearance', [P::OffboardingView], ['department', 'status', 'dates']],
        'profile-changes' => ['Personal detail changes', [P::EmployeesViewSensitive], ['department', 'status', 'dates']],
        'hr-requests' => ['HR requests', [P::RequestsProcess], ['department', 'status', 'dates']],
        'performance' => ['Performance reviews', [P::PerformanceViewAll, P::PerformanceManage, P::PerformanceAssess], ['department', 'cycle', 'status']],
        'headcount' => ['Headcount by department', [P::EmployeesViewAll], []],
        'documents' => ['Document expiry', [P::DocumentsView], ['department', 'dates']],
        'users' => ['User accounts', [P::UsersView], ['status']],
        'audit' => ['Audit log', [P::AuditView], ['dates']],
    ];

    public function __construct(private readonly LeaveCalendar $calendar, private readonly ExpiryService $expiry) {}

    /** @return list<array{name: string, title: string, filters: list<string>, statuses: list<string>}> */
    public function available(User $user): array
    {
        return collect(self::REPORTS)
            ->filter(fn (array $r, string $name) => $this->permits($user, $name))
            ->map(fn (array $r, string $name) => [
                'name' => $name, 'title' => $r[0], 'filters' => $r[2], 'statuses' => $this->statuses($name),
            ])->values()->all();
    }

    public function exists(string $name): bool
    {
        return isset(self::REPORTS[$name]);
    }

    public function permits(User $user, string $name): bool
    {
        return $user->canAny(array_map(fn (P $p) => $p->value, self::REPORTS[$name][1]));
    }

    /** @return list<string> */
    public function statuses(string $name): array
    {
        return match ($name) {
            'employees' => array_column(EmploymentStatus::cases(), 'value'),
            'leave-applications' => array_values(array_diff(array_column(LeaveStatus::cases(), 'value'), ['draft'])),
            'recruitment' => JobApplication::STATUSES,
            'contracts' => Contract::STATES,
            'onboarding', 'exits' => ['in_progress', 'completed', 'cancelled'],
            'profile-changes' => ['pending', 'approved', 'rejected', 'withdrawn'],
            'hr-requests' => HrRequest::STATUSES,
            'performance' => array_column(ReviewStage::cases(), 'value'),
            'users' => ['active', 'inactive'],
            default => [],
        };
    }

    public function title(string $name): string
    {
        return self::REPORTS[$name][0];
    }

    /**
     * The chosen filters in words, so a printed report says what it covers.
     *
     * @return array<string, string>
     */
    public function describe(array $filters): array
    {
        return array_filter([
            'Department' => isset($filters['department_id']) ? Department::find($filters['department_id'])?->name : null,
            'Cycle' => isset($filters['cycle_id']) ? PerformanceCycle::find($filters['cycle_id'])?->name : null,
            'Status' => isset($filters['status']) ? ucfirst(str_replace('_', ' ', $filters['status'])) : null,
            'Leave year' => isset($filters['year']) ? (string) $filters['year'] : null,
            'From' => $filters['from'] ?? null,
            'To' => $filters['to'] ?? null,
        ]);
    }

    /**
     * The page that shows one row in full, for screens only. Null when there is
     * none, or when this reader could not open it.
     *
     * @return array{name: string, params: array{id: string}, query?: array<string, string>}|null
     */
    public function link(User $user, string $name, Model $record): ?array
    {
        $to = fn (string $route, string $id) => ['name' => $route, 'params' => ['id' => $id]];
        // A report may cover people whose employee record stays closed to the reader.
        $person = fn (Employee $e, string $tab) => Employee::withTrashed()->visibleTo($user)->whereKey($e->id)->exists()
            ? $to('employee', $e->reference()) + ['query' => ['tab' => $tab]]
            : null;

        return match ($name) {
            'employees' => $to('employee', $record->reference()),
            'leave-applications' => $to('leave-detail', $record->reference()),
            'leave-balances' => $person($record->employee, 'leave'),
            'documents' => $person($record->employee, 'documents'),
            'contracts' => $to('contract', $record->reference()),
            'recruitment' => $to('application', $record->reference()),
            'onboarding' => $to('onboarding-detail', $record->reference()),
            'exits' => $to('offboarding-detail', $record->reference()),
            'profile-changes' => $person($record->employee, 'personal'),
            'hr-requests' => $to('request', $record->reference()),
            'performance' => $to('performance-review', $record->reference()),
            default => null,
        };
    }

    /**
     * @return array{columns: array<string, string>, query: Builder, row: callable}
     */
    public function build(User $user, string $name, array $filters): array
    {
        // Read once: a setting looked up for every exported row slows large reports.
        $warning = $name === 'contracts' ? max($this->expiry->warningDays()) : 0;
        $today = $this->expiry->today();
        $status = $filters['status'] ?? null;
        $department = $filters['department_id'] ?? null;
        $from = $filters['from'] ?? null;
        $to = $filters['to'] ?? null;
        $inDepartment = fn (Builder $q) => $q->when($department, fn ($q, $id) => $q
            ->whereHas('employee', fn ($e) => $e->where('department_id', $id)));
        // Timestamps are stored in UTC; the filter dates are local days.
        $between = function (Builder $q, string $column) use ($from, $to) {
            $zone = config('app.org_timezone');
            $q->when($from, fn ($q) => $q->where($column, '>=', now($zone)->parse($from, $zone)->startOfDay()->utc()))
                ->when($to, fn ($q) => $q->where($column, '<=', now($zone)->parse($to, $zone)->endOfDay()->utc()));

            return $q;
        };
        $date = fn ($value) => $value?->format('Y-m-d');
        $moment = fn ($value) => $value?->timezone(config('app.org_timezone'))->format('Y-m-d H:i');

        return match ($name) {
            'employees' => [
                'columns' => [
                    'number' => 'Employee number', 'name' => 'Name', 'department' => 'Department',
                    'designation' => 'Designation', 'type' => 'Employment type', 'status' => 'Status',
                    'joined' => 'Joined', 'contract_end' => 'Contract end',
                ],
                'query' => Employee::query()->visibleTo($user)->whereNull('deleted_at')
                    ->with('department', 'designation')
                    ->when($department, fn ($q, $id) => $q->where('department_id', $id))
                    ->when($status, fn ($q, $s) => $q->where('employment_status', $s)),
                'row' => fn (Employee $e) => [
                    'number' => $e->employee_number, 'name' => $e->full_name, 'department' => $e->department->name,
                    'designation' => $e->designation->title, 'type' => $e->employment_type->label(),
                    'status' => $e->employment_status->label(), 'joined' => $date($e->joined_on),
                    'contract_end' => $date($e->contract_end_on),
                ],
            ],
            'leave-applications' => [
                'columns' => [
                    'number' => 'Employee number', 'name' => 'Name', 'department' => 'Department', 'type' => 'Leave type',
                    'start' => 'First day', 'end' => 'Last day', 'days' => 'Days', 'status' => 'Status',
                ],
                'query' => $inDepartment(LeaveApplication::query()->visibleTo($user)->where('status', '!=', 'draft')
                    ->with('employee.department', 'leaveType')
                    ->when($status, fn ($q, $s) => $q->where('status', $s))
                    ->when($from, fn ($q, $d) => $q->whereDate('end_date', '>=', $d))
                    ->when($to, fn ($q, $d) => $q->whereDate('start_date', '<=', $d))),
                'row' => fn (LeaveApplication $a) => [
                    'number' => $a->employee->employee_number, 'name' => $a->employee->full_name,
                    'department' => $a->employee->department->name, 'type' => $a->leaveType->name,
                    'start' => $date($a->start_date).($a->starts_midday ? ' (midday)' : ''),
                    'end' => $date($a->end_date).($a->ends_midday ? ' (midday)' : ''), 'days' => $a->days,
                    'status' => $a->status->label(),
                ],
            ],
            'leave-balances' => [
                'columns' => [
                    'number' => 'Employee number', 'name' => 'Name', 'department' => 'Department', 'type' => 'Leave type',
                    'year' => 'Year', 'entitled' => 'Entitled', 'carried' => 'Carried over', 'adjusted' => 'Adjusted',
                    'used' => 'Used', 'pending' => 'Pending', 'available' => 'Available',
                ],
                'query' => LeaveBalance::query()->with('employee.department', 'leaveType')
                    ->where('leave_year', $filters['year'] ?? $this->calendar->yearOf($this->calendar->today()))
                    ->whereHas('employee', fn (Builder $e) => $e->leaveVisibleTo($user)
                        ->when($department, fn ($q, $id) => $q->where('department_id', $id))),
                'row' => fn (LeaveBalance $b) => [
                    'number' => $b->employee->employee_number, 'name' => $b->employee->full_name,
                    'department' => $b->employee->department->name, 'type' => $b->leaveType->name,
                    'year' => $b->leave_year, 'entitled' => $b->entitled, 'carried' => $b->carried_over,
                    'adjusted' => $b->adjusted, 'used' => $b->used, 'pending' => $b->pending,
                    'available' => $b->is_limited ? $b->available() : 'No limit',
                ],
            ],
            'contracts' => [
                'columns' => [
                    'number' => 'Employee number', 'name' => 'Name', 'department' => 'Department', 'type' => 'Contract type',
                    'start' => 'Start', 'end' => 'End', 'state' => 'State', 'recommendation' => 'Recommendation',
                    'decision' => 'Decision',
                ],
                'query' => $inDepartment(Contract::query()->visibleTo($user)->with('employee.department')
                    ->when($status, fn ($q, $s) => $q->inState($s, $today, $warning))),
                'row' => function (Contract $c) use ($date, $user, $today, $warning) {
                    $own = $c->employee->user_id === $user->id;
                    $words = fn (?string $v) => $v === null || $own ? '' : str_replace('_', ' ', $v);

                    return [
                        'number' => $c->employee->employee_number, 'name' => $c->employee->full_name,
                        'department' => $c->employee->department->name,
                        'type' => str_replace('_', ' ', $c->contract_type), 'start' => $date($c->start_date),
                        'end' => $date($c->end_date) ?? 'Open ended',
                        'state' => $c->state($today, $warning),
                        'recommendation' => $words($c->recommendation), 'decision' => $words($c->decision),
                    ];
                },
            ],
            'recruitment' => [
                'columns' => [
                    'vacancy' => 'Vacancy', 'department' => 'Department', 'name' => 'Applicant',
                    'applied' => 'Applied', 'status' => 'Stage', 'hired' => 'Hired',
                ],
                'query' => JobApplication::query()->with('vacancy.department', 'candidate')
                    ->when($status, fn ($q, $s) => $q->where('status', $s))
                    ->when($from, fn ($q, $d) => $q->whereDate('applied_on', '>=', $d))
                    ->when($to, fn ($q, $d) => $q->whereDate('applied_on', '<=', $d))
                    ->when($department, fn ($q, $id) => $q->whereHas('vacancy', fn ($v) => $v->where('department_id', $id))),
                'row' => fn (JobApplication $a) => [
                    'vacancy' => $a->vacancy->title, 'department' => $a->vacancy->department->name,
                    'name' => $a->candidate->full_name, 'applied' => $date($a->applied_on),
                    'status' => str_replace('_', ' ', $a->status), 'hired' => $a->employee_id ? 'Yes' : 'No',
                ],
            ],
            'onboarding' => [
                'columns' => [
                    'name' => 'Name', 'department' => 'Department', 'started' => 'Started', 'tasks' => 'Tasks',
                    'done' => 'Done', 'status' => 'Status',
                ],
                'query' => $inDepartment(Onboarding::query()->with('employee.department', 'tasks')
                    ->when($status, fn ($q, $s) => $q->where('status', $s))),
                'row' => fn (Onboarding $o) => [
                    'name' => $o->employee->full_name, 'department' => $o->employee->department->name,
                    'started' => $date($o->started_on), 'tasks' => $o->tasks->count(),
                    'done' => $o->tasks->where('status', '!=', 'pending')->count(),
                    'status' => str_replace('_', ' ', $o->status),
                ],
            ],
            'exits' => (function () use ($user, $status, $from, $to, $inDepartment, $date) {
                // Why people leave is HR's alone to read.
                $reasons = $user->can(P::OffboardingManage->value);

                return [
                    'columns' => [
                        'name' => 'Name', 'department' => 'Department', 'type' => 'Exit', 'notice' => 'Notice given',
                        'last' => 'Last working day', 'clearance' => 'Clearance', 'status' => 'Status',
                        ...($reasons ? ['why' => 'Main reason given'] : []),
                    ],
                    'query' => $inDepartment(Offboarding::query()->with('employee.department', 'tasks')
                        ->when($status, fn ($q, $s) => $q->where('status', $s))
                        ->when($from, fn ($q, $d) => $q->whereDate('last_working_day', '>=', $d))
                        ->when($to, fn ($q, $d) => $q->whereDate('last_working_day', '<=', $d))
                        ->orderByDesc('last_working_day')),
                    'row' => fn (Offboarding $o) => [
                        'name' => $o->employee->full_name, 'department' => $o->employee->department->name,
                        'type' => $o->exit_type->label(), 'notice' => $date($o->notice_given_on), 'last' => $date($o->last_working_day),
                        'clearance' => $o->tasks->where('status', '!=', 'pending')->count().' of '.$o->tasks->count(),
                        'status' => str_replace('_', ' ', $o->status),
                        ...($reasons ? ['why' => Offboarding::LEAVING_REASONS[$o->exit_interview['main_reason'] ?? ''] ?? null] : []),
                    ],
                ];
            })(),
            'profile-changes' => [
                'columns' => [
                    'name' => 'Name', 'department' => 'Department', 'fields' => 'What changes', 'requested' => 'Requested',
                    'status' => 'Status', 'decided_by' => 'Decided by',
                ],
                'query' => $between($inDepartment(ProfileChangeRequest::query()->with('employee.department', 'decider')
                    ->whereHas('employee', fn ($q) => $q->visibleTo($user))
                    ->when($status, fn ($q, $s) => $q->where('status', $s))), 'created_at')->latest('id'),
                'row' => fn (ProfileChangeRequest $r) => [
                    'name' => $r->employee->full_name, 'department' => $r->employee->department->name,
                    'fields' => collect($r->changes['personal'] ?? [])->keys()
                        ->map(fn ($f) => ProfileChangeRequest::FIELDS[$f] ?? $f)
                        ->concat(isset($r->changes['emergency_contacts']) ? ['Emergency contacts'] : [])
                        ->concat(isset($r->changes['next_of_kin']) ? ['Next of kin'] : [])->join(', '),
                    'requested' => $moment($r->created_at), 'status' => ucfirst($r->status), 'decided_by' => $r->decider?->name,
                ],
            ],
            'hr-requests' => [
                'columns' => [
                    'name' => 'Name', 'department' => 'Department', 'type' => 'Kind', 'subject' => 'Subject',
                    'status' => 'Status', 'sent' => 'Sent', 'closed' => 'Closed',
                ],
                'query' => $inDepartment($between(HrRequest::query()->with('employee.department')
                    ->when($status, fn ($q, $s) => $q->where('status', $s)), 'created_at')),
                'row' => fn (HrRequest $r) => [
                    'name' => $r->employee->full_name, 'department' => $r->employee->department->name,
                    'type' => str_replace('_', ' ', $r->type), 'subject' => $r->subject,
                    'status' => str_replace('_', ' ', $r->status), 'sent' => $moment($r->created_at),
                    'closed' => $moment($r->closed_at),
                ],
            ],
            'performance' => [
                'columns' => [
                    'number' => 'Employee number', 'name' => 'Name', 'department' => 'Department', 'cycle' => 'Cycle',
                    'stage' => 'Stage', 'self_score' => 'Self score', 'supervisor_score' => 'Supervisor score',
                    'final_score' => 'Final score', 'rating' => 'Final rating',
                ],
                'query' => $inDepartment(PerformanceReview::query()->visibleTo($user)
                    ->with('employee.department', 'cycle')
                    ->when($filters['cycle_id'] ?? null, fn ($q, $id) => $q->where('performance_cycle_id', $id))
                    ->when($status, fn ($q, $s) => $q->where('stage', $s))),
                'row' => function (PerformanceReview $r) use ($user) {
                    $own = $r->employee->user_id === $user->id;
                    // The same rules as the review itself.
                    $assessed = $own ? $r->stage === ReviewStage::Completed : $r->supervisor_submitted_at !== null;

                    return [
                        'number' => $r->employee->employee_number, 'name' => $r->employee->full_name,
                        'department' => $r->employee->department->name, 'cycle' => $r->cycle->name,
                        'stage' => $r->stage->label(), 'self_score' => $r->self_score,
                        'supervisor_score' => $assessed ? $r->supervisor_score : null,
                        'final_score' => $r->final_score, 'rating' => $r->final_rating,
                    ];
                },
            ],
            'headcount' => [
                'columns' => [
                    'code' => 'Code', 'department' => 'Department', 'head' => 'Head', 'current' => 'Current staff',
                    'former' => 'Left', 'total' => 'All records',
                ],
                'query' => Department::query()->with('head')->withCount([
                    'employees',
                    'employees as current_count' => fn ($q) => $q->whereIn('employment_status', EmploymentStatus::currentValues()),
                ]),
                'row' => fn (Department $d) => [
                    'code' => $d->code, 'department' => $d->name, 'head' => $d->head?->full_name,
                    'current' => (int) $d->current_count, 'former' => $d->employees_count - $d->current_count,
                    'total' => (int) $d->employees_count,
                ],
            ],
            'documents' => [
                'columns' => [
                    'number' => 'Employee number', 'name' => 'Name', 'department' => 'Department', 'category' => 'Category',
                    'title' => 'Document', 'issued' => 'Issued', 'expires' => 'Expires',
                ],
                // A replaced document has already been dealt with.
                'query' => EmployeeDocument::query()->verified()->with('employee.department', 'category')
                    ->whereNotNull('expires_on')->whereDoesntHave('replacement')
                    ->whereHas('employee', fn (Builder $e) => $e->visibleTo($user)->whereNull('deleted_at')
                        ->when($department, fn ($q, $id) => $q->where('department_id', $id)))
                    ->when($from, fn ($q, $d) => $q->whereDate('expires_on', '>=', $d))
                    ->when($to, fn ($q, $d) => $q->whereDate('expires_on', '<=', $d)),
                'row' => fn (EmployeeDocument $d) => [
                    'number' => $d->employee->employee_number, 'name' => $d->employee->full_name,
                    'department' => $d->employee->department->name, 'category' => $d->category->name,
                    'title' => $d->title, 'issued' => $date($d->issued_on), 'expires' => $date($d->expires_on),
                ],
            ],
            'users' => [
                'columns' => [
                    'name' => 'Name', 'email' => 'Email', 'roles' => 'Roles', 'state' => 'Account', 'last' => 'Last sign-in',
                ],
                'query' => User::query()->with('roles')
                    ->when($status, fn ($q, $s) => $q->where('is_active', $s === 'active')),
                'row' => fn (User $u) => [
                    'name' => $u->name, 'email' => $u->email, 'roles' => $u->roles->pluck('name')->join(', '),
                    'state' => $u->is_active ? 'Active' : 'Inactive', 'last' => $moment($u->last_login_at),
                ],
            ],
            'audit' => [
                'columns' => [
                    'when' => 'When', 'user' => 'User', 'action' => 'Action', 'record' => 'Record', 'ip' => 'IP address',
                ],
                'query' => $between(AuditLog::query()->with('user'), 'created_at'),
                'row' => fn (AuditLog $l) => [
                    'when' => $moment($l->created_at), 'user' => $l->user ? ($l->user->email ?? $l->user->name) : 'System', 'action' => $l->action,
                    'record' => $l->auditable_type ? class_basename($l->auditable_type)." {$l->auditable_id}" : '',
                    'ip' => $l->ip_address,
                ],
            ],
        };
    }
}
