<?php

namespace App\Services;

use App\Enums\EmploymentStatus;
use App\Enums\EmploymentType;
use App\Enums\LeaveStatus;
use App\Enums\PermissionName as P;
use App\Enums\ReviewStage;
use App\Models\Announcement;
use App\Models\Contract;
use App\Models\Employee;
use App\Models\EmploymentHistory;
use App\Models\HrRequest;
use App\Models\JobApplication;
use App\Models\JobVacancy;
use App\Models\LeaveApplication;
use App\Models\LeaveBalance;
use App\Models\Offboarding;
use App\Models\Onboarding;
use App\Models\OnboardingTask;
use App\Models\PerformanceCycle;
use App\Models\PerformanceReview;
use App\Models\ProfileChangeRequest;
use App\Models\User;
use App\Services\Leave\ApproverResolver;
use App\Services\Leave\BalanceService;
use App\Services\Leave\LeaveCalendar;
use App\Services\Performance\ReviewerResolver;
use Illuminate\Database\Eloquent\Builder;

/**
 * Dashboard figures, all read from current records. Each section appears only
 * for people entitled to it and is limited to what they may see.
 */
class DashboardService
{
    public function __construct(
        private readonly ExpiryService $expiry,
        private readonly LeaveCalendar $calendar,
        private readonly BalanceService $balances,
        private readonly ApproverResolver $approvers,
        private readonly ReviewerResolver $reviewers,
        private readonly OnboardingService $onboarding,
    ) {}

    /** Organisation-wide figures for HR. */
    public function organisation(User $user): ?array
    {
        if (! $user->can(P::EmployeesViewAll->value)) {
            return null;
        }

        $current = fn () => Employee::query()->whereIn('employment_status', EmploymentStatus::currentValues());
        $total = Employee::count();
        $active = Employee::where('employment_status', EmploymentStatus::Active->value)->count();
        $window = max($this->expiry->warningDays());

        $data = [
            'employees' => ['total' => $total, 'active' => $active, 'inactive' => $total - $active],
            'by_department' => $current()->join('departments', 'departments.id', '=', 'employees.department_id')
                ->groupBy('departments.name')->orderBy('departments.name')
                ->selectRaw('departments.name as label, COUNT(*) as total')->toBase()->get()
                ->map(fn ($r) => ['label' => $r->label, 'total' => (int) $r->total]),
            'by_type' => $current()->groupBy('employment_type')
                ->selectRaw('employment_type, COUNT(*) as total')->toBase()->get()
                ->map(fn ($r) => ['label' => EmploymentType::from($r->employment_type)->label(), 'total' => (int) $r->total]),
            'expiry_window_days' => $window,
            'contracts_ending' => $this->expiry->contractsEnding($window)->limit(10)->get()
                ->map(fn (Employee $e) => [
                    'id' => $e->id, 'reference' => $e->reference(), 'full_name' => $e->full_name, 'ends_on' => $e->contract_end_on->format('Y-m-d'),
                ]),
            // The lists show the first ten; the totals count everyone.
            'contracts_ending_total' => $this->expiry->contractsEnding($window)->count(),
            'contracts_overdue_total' => $this->expiry->contractsOverdue()->count(),
            'probations_ending_total' => $this->expiry->probationsEnding($window)->count(),
            'contracts_overdue' => $this->expiry->contractsOverdue()->limit(10)->get()
                ->map(fn (Employee $e) => [
                    'id' => $e->id, 'reference' => $e->reference(), 'full_name' => $e->full_name, 'ended_on' => $e->contract_end_on->format('Y-m-d'),
                ]),
            'probations_ending' => $this->expiry->probationsEnding($window)->limit(10)->get()
                ->map(fn (Employee $e) => [
                    'id' => $e->id, 'reference' => $e->reference(), 'full_name' => $e->full_name, 'ends_on' => $e->probation_end_on->format('Y-m-d'),
                ]),
            'documents_expiring' => $user->can(P::DocumentsView->value)
                ? $this->expiry->documentsExpiring($window)->count() : null,
        ];

        $data['workforce'] = $this->workforce();
        $data['anniversaries'] = $this->anniversaries();

        if ($user->can(P::LeaveViewAll->value)) {
            $data['leave'] = $this->leaveFigures($user, fn (Builder $q) => $q);
            $data['away_today'] = $this->awayToday();
        }

        if ($user->can(P::OffboardingView->value)) {
            $data['exits'] = [
                'in_progress' => Offboarding::where('status', 'in_progress')->count(),
                'upcoming' => Offboarding::with('employee')->where('status', 'in_progress')
                    ->orderBy('last_working_day')->limit(8)->get()
                    ->map(fn (Offboarding $o) => [
                        'reference' => $o->reference(), 'full_name' => $o->employee->full_name,
                        'exit' => $o->exit_type->label(), 'last_working_day' => $o->last_working_day->format('Y-m-d'),
                    ]),
            ];
        }

        if ($user->can(P::EmployeesViewSensitive->value)) {
            $data['profile_changes'] = ProfileChangeRequest::where('status', 'pending')
                ->whereHas('employee', fn ($q) => $q->visibleTo($user))->count();
        }

        if ($user->can(P::RecruitmentView->value)) {
            $data['recruitment'] = [
                'active_vacancies' => JobVacancy::whereIn('status', ['published', 'applications_open'])->count(),
                'open_applications' => JobApplication::whereNotIn('status', ['rejected', 'selected'])->count(),
                'selected_awaiting_hire' => JobApplication::where('status', 'selected')->whereNull('employee_id')->count(),
            ];
        }

        if ($user->can(P::OnboardingView->value)) {
            $running = Onboarding::where('status', 'in_progress')->withCount([
                'tasks', 'tasks as done_count' => fn ($q) => $q->where('status', '!=', 'pending'),
            ])->get();
            $tasks = $running->sum('tasks_count');
            $data['onboarding'] = [
                'in_progress' => $running->count(),
                'progress' => $tasks ? (int) round($running->sum('done_count') * 100 / $tasks) : 0,
            ];
        }

        if ($user->can(P::RequestsProcess->value)) {
            $data['open_requests'] = HrRequest::whereIn('status', ['open', 'in_progress'])->count();
        }

        if (PerformanceReview::seesEverything($user)) {
            $data['performance'] = [
                'open_cycles' => PerformanceCycle::where('status', 'open')->count(),
                ...$this->reviewProgress($user, fn (Builder $q) => $q),
            ];
        }

        return $data;
    }

    /**
     * Headcount at the end of each of the last twelve months, people joining and
     * leaving each month, and the turnover rate over the year.
     */
    private function workforce(): array
    {
        $today = $this->expiry->today();
        // When each former employee left: their most recent move to a status that ends employment.
        $ended = array_map(fn (EmploymentStatus $s) => $s->label(), array_filter(EmploymentStatus::cases(), fn ($s) => ! $s->isCurrent()));
        $leftOn = EmploymentHistory::query()->where('change_type', 'status_changed')
            ->whereIn('employee_id', Employee::withTrashed()->whereNotIn('employment_status', EmploymentStatus::currentValues())->select('id'))
            ->orderBy('effective_on')->get(['employee_id', 'effective_on', 'changes'])
            ->filter(fn (EmploymentHistory $h) => in_array($h->getAttribute('changes')['Employment status']['to'] ?? null, $ended, true))
            ->mapWithKeys(fn (EmploymentHistory $h) => [$h->employee_id => $h->effective_on->format('Y-m-d')]);

        $people = Employee::withTrashed()->get(['id', 'joined_on', 'employment_status'])
            ->map(fn (Employee $e) => [
                'joined' => $e->joined_on->format('Y-m-d'),
                // A former employee with no recorded leaving date is counted as gone from the start of the window.
                'left' => $e->employment_status->isCurrent() ? null : ($leftOn[$e->id] ?? '0000-00-00'),
            ]);

        $months = [];
        for ($i = 11; $i >= 0; $i--) {
            $start = $today->startOfMonth()->subMonthsNoOverflow($i);
            $end = $i === 0 ? $today : $start->endOfMonth();
            [$from, $to] = [$start->toDateString(), $end->toDateString()];
            $months[] = [
                'month' => $start->format('M Y'),
                'headcount' => $people->filter(fn ($p) => $p['joined'] <= $to && ($p['left'] === null || $p['left'] > $to))->count(),
                'joined' => $people->filter(fn ($p) => $p['joined'] >= $from && $p['joined'] <= $to)->count(),
                'left' => $people->filter(fn ($p) => $p['left'] !== null && $p['left'] >= $from && $p['left'] <= $to)->count(),
            ];
        }

        $average = array_sum(array_column($months, 'headcount')) / max(1, count($months));
        $leavers = array_sum(array_column($months, 'left'));

        return [
            'months' => $months,
            'joined_12m' => array_sum(array_column($months, 'joined')),
            'left_12m' => $leavers,
            'turnover_rate' => $average > 0 ? round($leavers * 100 / $average, 1) : 0.0,
        ];
    }

    /** Current staff reaching a whole number of years with the organisation in the next 30 days. */
    private function anniversaries(): array
    {
        $today = $this->expiry->today();

        return Employee::query()->whereIn('employment_status', EmploymentStatus::currentValues())
            ->get(['id', 'employee_number', 'first_name', 'middle_name', 'last_name', 'joined_on', 'created_at'])
            ->map(function (Employee $e) use ($today) {
                $joined = $e->joined_on->toImmutable();
                $years = (int) floor($joined->diffInYears($today)) + 1;
                $next = $joined->addYearsNoOverflow((int) $years);

                return ['employee' => $e, 'on' => $next, 'years' => (int) $years];
            })
            ->filter(fn ($a) => $a['on']->lte($today->addDays(30)))
            ->sortBy(fn ($a) => $a['on']->toDateString())->take(8)->values()
            ->map(fn ($a) => [
                'reference' => $a['employee']->reference(), 'full_name' => $a['employee']->full_name,
                'years' => $a['years'], 'on' => $a['on']->format('Y-m-d'),
            ])->all();
    }

    /** People on approved leave today. */
    private function awayToday(): array
    {
        $today = $this->expiry->today()->toDateString();
        $away = LeaveApplication::with('employee.department', 'leaveType')
            ->where('status', LeaveStatus::Approved->value)
            ->whereDate('start_date', '<=', $today)->whereDate('end_date', '>=', $today)
            ->orderBy('end_date');

        return [
            'total' => (clone $away)->count(),
            'people' => $away->limit(10)->get()->map(fn (LeaveApplication $a) => [
                'full_name' => $a->employee->full_name, 'department' => $a->employee->department->name,
                'type' => $a->leaveType->name, 'back_on' => $a->end_date->format('Y-m-d'),
                'reference' => $a->reference(),
            ])->all(),
        ];
    }

    /** The people a head or supervisor is responsible for. */
    public function team(User $user): ?array
    {
        if ($user->can(P::EmployeesViewAll->value)
            || ! $user->canAny([P::EmployeesViewDepartment->value, P::EmployeesViewTeam->value])
            || $user->employee === null) {
            return null;
        }

        $members = fn () => Employee::query()->visibleTo($user)
            ->whereKeyNot($user->employee->id)
            ->whereIn('employment_status', EmploymentStatus::currentValues());

        if (! $members()->exists()) {
            return null;
        }

        return [
            'headcount' => $members()->count(),
            'members' => $members()->with('designation')->orderBy('last_name')->limit(10)->get()
                ->map(fn (Employee $e) => [
                    'id' => $e->id, 'reference' => $e->reference(), 'full_name' => $e->full_name, 'designation' => $e->designation->title,
                ]),
            'contracts_to_review' => $user->can(P::ContractsRecommend->value)
                ? Contract::query()->visibleTo($user)->where('status', 'active')
                    ->whereNull('recommendation')->whereNull('decision')
                    ->whereIn('employee_id', $members()->select('employees.id'))
                    ->whereDate('end_date', '<=', $this->expiry->today()->addDays(max($this->expiry->warningDays()))->toDateString())
                    ->count()
                : null,
            'leave' => $this->leaveFigures($user, fn (Builder $q) => $q
                ->whereIn('employee_id', $members()->select('employees.id'))),
            'performance' => $user->can(P::PerformanceAssess->value)
                ? [
                    'awaiting_me' => count($this->reviewers->awaiting($user)),
                    ...$this->reviewProgress($user, fn (Builder $q) => $q
                        ->whereIn('employee_id', $members()->select('employees.id'))),
                ]
                : null,
        ];
    }

    /** The signed-in person's own work. */
    public function personal(User $user): array
    {
        $employee = $user->employee?->load('department', 'designation', 'manager');

        $data = [
            'pending_tasks' => OnboardingTask::query()->assignedTo($user)->where('status', 'pending')
                ->whereHas('onboarding', fn ($q) => $q->where('status', 'in_progress'))->count(),
            'unread_notifications' => $user->unreadNotifications()->count(),
            'announcements' => Announcement::query()->currentFor($user)->latest('published_at')->limit(3)->get()
                ->map(fn (Announcement $a) => [
                    'id' => $a->id, 'title' => $a->title, 'published_at' => $a->published_at->toIso8601String(),
                ]),
            'employment' => null,
            'reviews_waiting' => count($this->reviewers->awaiting($user)),
        ];

        if (! $employee) {
            return $data;
        }

        $year = $this->calendar->yearOf($this->calendar->today());

        return [
            ...$data,
            'onboarding' => $this->ownOnboarding($employee),
            'employment' => [
                'employee_number' => $employee->employee_number,
                'department' => $employee->department->name,
                'designation' => $employee->designation->title,
                'manager' => $employee->manager?->full_name,
                'joined_on' => $employee->joined_on->format('Y-m-d'),
                'contract_end_on' => $employee->contract_end_on?->format('Y-m-d'),
            ],
            'balances' => $employee->employment_status->isCurrent()
                ? collect($this->balances->syncAll($employee, $year))->map(fn (LeaveBalance $b) => [
                    'leave_type' => $b->leaveType->name,
                    'available' => $b->is_limited ? $b->available() : null,
                    'used' => $b->used,
                ])->values()
                : [],
            'recent_leave' => LeaveApplication::where('employee_id', $employee->id)->with('leaveType')
                ->latest('id')->limit(5)->get()->map(fn (LeaveApplication $a) => [
                    'id' => $a->id, 'reference' => $a->reference(), 'leave_type' => $a->leaveType->name, 'status' => $a->status->value,
                    'start_date' => $a->start_date->format('Y-m-d'), 'end_date' => $a->end_date->format('Y-m-d'),
                    'starts_midday' => $a->starts_midday, 'ends_midday' => $a->ends_midday,
                ]),
            'open_requests' => HrRequest::where('employee_id', $employee->id)
                ->whereIn('status', ['open', 'in_progress'])->count(),
            'reviews' => PerformanceReview::where('employee_id', $employee->id)
                ->whereIn('stage', ReviewStage::openValues())
                ->whereHas('cycle', fn ($q) => $q->where('status', 'open'))
                ->with('cycle')->latest('id')->get()->map(fn (PerformanceReview $r) => [
                    'id' => $r->id, 'reference' => $r->reference(), 'cycle' => $r->cycle->name, 'stage' => $r->stage->value,
                    'stage_label' => $r->stage->label(), 'due_on' => $r->cycle->due_on?->format('Y-m-d'),
                ]),
        ];
    }

    /** Progress of onboarding under way, or an offer to start it. Null when neither applies. */
    private function ownOnboarding(Employee $employee): ?array
    {
        $record = Onboarding::where('employee_id', $employee->id)->where('status', 'in_progress')
            ->withCount(['tasks', 'tasks as done_count' => fn ($q) => $q->where('status', '!=', 'pending')])
            ->first();

        if ($record) {
            return ['status' => 'in_progress', 'done' => $record->done_count, 'total' => $record->tasks_count];
        }

        return $this->onboarding->selfServiceTemplates($employee)->isNotEmpty() ? ['status' => 'available'] : null;
    }

    /** Reviews in open cycles, leaving out cancelled ones. */
    private function reviewProgress(User $user, callable $limit): array
    {
        $counts = $limit(PerformanceReview::query()->visibleTo($user))
            ->whereHas('cycle', fn ($q) => $q->where('status', 'open'))
            ->where('stage', '!=', ReviewStage::Cancelled->value)
            ->groupBy('stage')->selectRaw('stage, COUNT(*) as total')->toBase()->pluck('total', 'stage');
        $total = (int) $counts->sum();
        $completed = (int) ($counts[ReviewStage::Completed->value] ?? 0);

        return [
            'reviews' => $total,
            'completed' => $completed,
            'progress' => $total ? (int) round($completed * 100 / $total) : 0,
            'by_stage' => collect(ReviewStage::cases())
                ->filter(fn (ReviewStage $s) => isset($counts[$s->value]))
                ->map(fn (ReviewStage $s) => ['label' => $s->label(), 'total' => (int) $counts[$s->value]])->values(),
        ];
    }

    private function leaveFigures(User $user, callable $limit): array
    {
        $today = $this->calendar->today()->toDateString();
        $applications = fn () => $limit(LeaveApplication::query()->visibleTo($user));

        $utilisation = $limit(LeaveBalance::query())
            ->where('leave_year', $this->calendar->yearOf($this->calendar->today()))
            ->join('leave_types', 'leave_types.id', '=', 'leave_balances.leave_type_id')
            ->groupBy('leave_types.name')->orderBy('leave_types.name')
            ->selectRaw('leave_types.name as label, SUM(used) as used, SUM(entitled + carried_over + adjusted) as allocated')
            ->toBase()->get()
            ->map(fn ($r) => ['label' => $r->label, 'used' => (float) $r->used, 'allocated' => (float) $r->allocated]);

        return [
            'pending' => $applications()->whereIn('status', LeaveStatus::openValues())->count(),
            'awaiting_me' => count($this->approvers->awaiting($user)),
            'away_today' => $applications()->where('status', LeaveStatus::Approved->value)
                ->whereDate('start_date', '<=', $today)->whereDate('end_date', '>=', $today)->count(),
            'utilisation' => $utilisation,
        ];
    }
}
