<?php

namespace App\Services\Leave;

use App\Enums\ApproverType;
use App\Enums\LeaveStatus;
use App\Enums\PermissionName;
use App\Models\Department;
use App\Models\Employee;
use App\Models\LeaveApplication;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Who may decide the current step. Worked out at the time of asking, so changes
 * of manager or head take effect on applications already waiting.
 */
class ApproverResolver
{
    /** Lookups shared while many applications are checked at once; null otherwise. */
    private ?array $memo = null;

    public function __construct(private readonly LeaveCalendar $calendar) {}

    /** How the user may act on the current step, or null if they may not. */
    public function actingAs(LeaveApplication $application, User $user): ?string
    {
        // Nobody decides their own leave, or leave they entered for someone else.
        if (! $application->status->isOpen() || $application->isOwnedBy($user)
            || $application->wasEnteredBy($user) || ! $user->is_active) {
            return null;
        }

        $match = $this->approvers($application)->first(fn (array $a) => $a['user']->id === $user->id);

        if ($match) {
            return $match['as'];
        }

        return $user->can(PermissionName::LeaveOverride->value) ? 'override' : null;
    }

    /** @return list<int> applications whose current step this user is expected to decide */
    public function awaiting(User $user): array
    {
        if (! $user->canAny([
            PermissionName::LeaveApproveAssigned->value,
            PermissionName::LeaveApproveHr->value,
            PermissionName::LeaveOverride->value,
        ])) {
            return [];
        }

        // Open applications are a small working set, so each is checked in turn.
        $applications = LeaveApplication::query()->visibleTo($user)
            ->whereIn('status', LeaveStatus::openValues())
            ->with(['employee.manager', 'approvals'])
            ->get();

        $this->memo = [];

        try {
            $this->prime($applications);

            // Override alone does not put every application in someone's queue.
            return $applications
                ->filter(fn (LeaveApplication $a) => in_array($this->actingAs($a, $user), ['assigned', 'substitute'], true))
                ->pluck('id')->values()->all();
        } finally {
            $this->memo = null;
        }
    }

    /**
     * The people the current step is waiting for.
     *
     * @return Collection<int, array{user: User, as: string}>
     */
    public function approvers(LeaveApplication $application): Collection
    {
        $step = $application->approvals->firstWhere('sequence', $application->current_step);

        if (! $step) {
            return collect();
        }

        $applicant = $application->employee;
        // Whoever entered it for the employee is passed over, like the employee.
        $enteredBy = $application->applied_by;

        if ($step->approver_type === ApproverType::Hr) {
            return $this->hr($applicant, 'assigned', $enteredBy);
        }

        $heads = $this->departmentHeads($applicant, $enteredBy);

        if ($step->approver_type === ApproverType::Supervisor) {
            $manager = $this->usable($applicant->manager, $applicant, $enteredBy);
            $candidates = collect([$manager, ...$heads])->filter()->unique('id')->values();
            $primary = $manager;
        } else {
            $candidates = $heads;
            $primary = $heads->first();
        }

        $substitute = $candidates->first(fn (User $u) => $u->id !== $primary?->id);
        $result = collect();

        if ($primary) {
            $result->push(['user' => $primary, 'as' => 'assigned']);
        }

        // A substitute stands in when the primary approver is missing or away.
        if (! $primary || $this->isAway($primary)) {
            if ($substitute) {
                $result->push(['user' => $substitute, 'as' => 'substitute']);
            } else {
                $result = $result->concat($this->hr($applicant, 'substitute', $enteredBy));
            }
        }

        return $result->unique(fn (array $a) => $a['user']->id)->values();
    }

    /** @return Collection<int, array{user: User, as: string}> */
    private function hr(Employee $applicant, string $as, ?int $enteredBy = null): Collection
    {
        $users = $this->remember('hr', fn () => User::permission(PermissionName::LeaveApproveHr->value)
            ->where('is_active', true)->with('roles')->get()->toBase())
            ->reject(fn (User $u) => $u->id === $applicant->user_id || $u->id === $enteredBy);

        // System administrators are asked only when nobody else can act.
        $regular = $users->reject(fn (User $u) => $u->isSuperAdministrator());

        return ($regular->isNotEmpty() ? $regular : $users)
            ->map(fn (User $u) => ['user' => $u, 'as' => $as])->values();
    }

    /** Heads from the employee's department upwards. @return Collection<int, User> */
    private function departmentHeads(Employee $applicant, ?int $enteredBy = null): Collection
    {
        $heads = collect();
        $seen = [];
        $department = $this->department($applicant->department_id);

        while ($department && ! isset($seen[$department->id])) {
            $seen[$department->id] = true;
            $heads->push($this->usable($department->head, $applicant, $enteredBy));
            $department = $department->parent_id ? $this->department($department->parent_id) : null;
        }

        return $heads->filter()->unique('id')->values();
    }

    /** The employee's account, if that person is able to approve for the applicant. */
    private function usable(?Employee $approver, Employee $applicant, ?int $enteredBy = null): ?User
    {
        if (! $approver || $approver->id === $applicant->id || $approver->trashed()
            || ! $approver->employment_status->isCurrent() || ! $approver->user_id) {
            return null;
        }

        $user = $this->remember("user:{$approver->user_id}",
            fn () => User::with('roles.permissions', 'permissions')->find($approver->user_id));

        return $user && $user->is_active && $user->id !== $applicant->user_id && $user->id !== $enteredBy
            && $user->can(PermissionName::LeaveApproveAssigned->value) ? $user : null;
    }

    private function isAway(User $user): bool
    {
        $today = $this->calendar->today()->toDateString();

        return $this->remember("away:{$user->id}", fn () => LeaveApplication::query()
            ->where('status', LeaveStatus::Approved->value)
            ->whereDate('start_date', '<=', $today)
            ->whereDate('end_date', '>=', $today)
            ->whereHas('employee', fn ($q) => $q->where('user_id', $user->id))
            ->exists());
    }

    /** Fetches everyone who could be asked at once, rather than one application at a time. */
    private function prime(Collection $applications): void
    {
        $departments = Department::with('head')->get();
        $ids = $applications->pluck('employee.manager.user_id')
            ->concat($departments->pluck('head.user_id'))->filter()->unique()->values();
        $today = $this->calendar->today()->toDateString();
        $away = Employee::query()->whereIn('user_id', $ids)
            ->whereIn('id', LeaveApplication::query()
                ->where('status', LeaveStatus::Approved->value)
                ->whereDate('start_date', '<=', $today)
                ->whereDate('end_date', '>=', $today)
                ->select('employee_id'))
            ->pluck('user_id')->flip();

        foreach ($departments as $department) {
            $this->memo["department:{$department->id}"] = $department;
        }

        foreach (User::with('roles.permissions', 'permissions')->findMany($ids) as $user) {
            $this->memo["user:{$user->id}"] = $user;
            $this->memo["away:{$user->id}"] = $away->has($user->id);
        }
    }

    private function department(int $id): ?Department
    {
        return $this->remember("department:{$id}", fn () => Department::with('head')->find($id));
    }

    private function remember(string $key, callable $find): mixed
    {
        if ($this->memo === null) {
            return $find();
        }

        if (! array_key_exists($key, $this->memo)) {
            $this->memo[$key] = $find();
        }

        return $this->memo[$key];
    }
}
