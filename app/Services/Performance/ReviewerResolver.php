<?php

namespace App\Services\Performance;

use App\Enums\PermissionName;
use App\Enums\ReviewStage;
use App\Models\Department;
use App\Models\Employee;
use App\Models\PerformanceReview;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Who a review is waiting for. Worked out at the time of asking, so a change of
 * manager or head applies to reviews already in progress.
 */
class ReviewerResolver
{
    /** Lookups shared while many reviews are checked at once; null otherwise. */
    private ?array $memo = null;

    /** @return list<int> open reviews whose current stage this user is expected to act on */
    public function awaiting(User $user): array
    {
        $reviews = PerformanceReview::query()->visibleTo($user)
            ->whereIn('stage', ReviewStage::openValues())
            ->whereHas('cycle', fn ($q) => $q->where('status', 'open'))
            ->with('cycle', 'employee')->get();

        $this->memo = [];

        try {
            $this->prime($reviews);

            // Being able to step in does not put a review in a person's queue.
            return $reviews->filter(fn (PerformanceReview $r) => $this->actingAs($r, $user) === 'assigned')
                ->pluck('id')->values()->all();
        } finally {
            $this->memo = null;
        }
    }

    /** How the user may act on the current stage: 'assigned', 'override' or null. */
    public function actingAs(PerformanceReview $review, User $user): ?string
    {
        if (! $review->stage->isOpen() || $review->cycle->status !== 'open' || ! $user->is_active) {
            return null;
        }

        // Only the person concerned writes a self-assessment, and does nothing else on their own review.
        if ($review->stage === ReviewStage::Self) {
            return $review->isOwnedBy($user) ? 'assigned' : null;
        }

        if ($review->isOwnedBy($user)) {
            return null;
        }

        if ($this->expected($review)->contains('id', $user->id)) {
            return 'assigned';
        }

        // HR may step in so that a review never stalls. History shows who acted.
        return $user->can(PermissionName::PerformanceManage->value) ? 'override' : null;
    }

    /** @return Collection<int, User> the people expected to act on the current stage */
    public function expected(PerformanceReview $review): Collection
    {
        $employee = $review->employee;

        return match ($review->stage) {
            ReviewStage::Self => collect([$employee->user()->first()])->filter()->values(),
            ReviewStage::Planning, ReviewStage::Supervisor => $this->orHr($this->supervisor($employee), $employee),
            ReviewStage::Head => $this->orHr($this->head($employee, $review->supervisor_submitted_by), $employee),
            ReviewStage::Hr => $this->hr($employee),
            default => collect(),
        };
    }

    /** The reporting manager, or the nearest department head when there is none able to assess. */
    public function supervisor(Employee $employee): ?User
    {
        $manager = $employee->manager_id === null ? null
            : $this->remember("employee:{$employee->manager_id}", fn () => Employee::withTrashed()->find($employee->manager_id));

        return $this->usable($manager, $employee) ?? $this->head($employee, null);
    }

    /** The nearest department head other than the person who made the supervisor assessment. */
    public function head(Employee $employee, ?int $except): ?User
    {
        $seen = [];
        $id = $employee->department_id;

        while ($id !== null && ! isset($seen[$id])) {
            $seen[$id] = true;
            $department = $this->remember("department:{$id}", fn () => Department::with('head')->find($id));
            $user = $this->usable($department?->head, $employee);

            if ($user && $user->id !== $except) {
                return $user;
            }

            $id = $department?->parent_id;
        }

        return null;
    }

    /** @return Collection<int, User> */
    public function hr(Employee $employee): Collection
    {
        return $this->remember('hr', fn () => User::permission(PermissionName::PerformanceManage->value)
            ->where('is_active', true)->get()->toBase())
            ->reject(fn (User $u) => $u->id === $employee->user_id)->values();
    }

    /** @return Collection<int, User> */
    private function orHr(?User $user, Employee $employee): Collection
    {
        return $user ? collect([$user]) : $this->hr($employee);
    }

    /** The person's account, if they are able to assess this employee. */
    private function usable(?Employee $assessor, Employee $employee): ?User
    {
        if (! $assessor || $assessor->id === $employee->id || $assessor->trashed()
            || ! $assessor->employment_status->isCurrent() || ! $assessor->user_id) {
            return null;
        }

        $user = $this->remember("user:{$assessor->user_id}",
            fn () => User::with('roles.permissions', 'permissions')->find($assessor->user_id));

        return $user && $user->is_active && $user->id !== $employee->user_id
            && $user->can(PermissionName::PerformanceAssess->value) ? $user : null;
    }

    /** Fetches managers, heads and their accounts at once, rather than one review at a time. */
    private function prime(Collection $reviews): void
    {
        $departments = Department::with('head')->get();
        $managers = Employee::withTrashed()
            ->findMany($reviews->pluck('employee.manager_id')->filter()->unique()->values());
        $accounts = $managers->pluck('user_id')->concat($departments->pluck('head.user_id'))
            ->filter()->unique()->values();

        foreach ($departments as $department) {
            $this->memo["department:{$department->id}"] = $department;
        }

        foreach ($managers as $manager) {
            $this->memo["employee:{$manager->id}"] = $manager;
        }

        foreach (User::with('roles.permissions', 'permissions')->findMany($accounts) as $user) {
            $this->memo["user:{$user->id}"] = $user;
        }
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
