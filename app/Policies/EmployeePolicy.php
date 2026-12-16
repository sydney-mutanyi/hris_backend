<?php

namespace App\Policies;

use App\Enums\PermissionName;
use App\Models\Employee;
use App\Models\User;

/**
 * Record visibility is enforced first by Employee::visibleTo (route binding
 * returns 404 outside it). These checks decide what may be done with a record.
 */
class EmployeePolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->canAny([
            PermissionName::EmployeesViewAll->value,
            PermissionName::EmployeesViewDepartment->value,
            PermissionName::EmployeesViewTeam->value,
        ]);
    }

    public function create(User $actor): bool
    {
        return $actor->can(PermissionName::EmployeesManage->value);
    }

    public function update(User $actor, Employee $employee): bool
    {
        return $this->create($actor) && ! $employee->trashed();
    }

    public function viewSensitive(User $actor, Employee $employee): bool
    {
        return $employee->isOwnedBy($actor) || $actor->can(PermissionName::EmployeesViewSensitive->value);
    }

    public function updateSensitive(User $actor, Employee $employee): bool
    {
        return $this->update($actor, $employee) && $actor->can(PermissionName::EmployeesViewSensitive->value);
    }

    /** Nobody changes their own employment status. */
    public function changeStatus(User $actor, Employee $employee): bool
    {
        return $this->update($actor, $employee) && ! $employee->isOwnedBy($actor);
    }

    /** Nobody changes their own reporting line, so nobody picks their own approver. */
    public function changeManager(User $actor, Employee $employee): bool
    {
        return $this->update($actor, $employee) && ! $employee->isOwnedBy($actor);
    }

    public function archive(User $actor, Employee $employee): bool
    {
        return $this->create($actor) && ! $employee->isOwnedBy($actor);
    }

    public function manageAccount(User $actor, Employee $employee): bool
    {
        return $actor->can(PermissionName::EmployeesCreateAccount->value)
            && ! $employee->trashed() && ! $employee->isOwnedBy($actor);
    }

    public function viewHistory(User $actor, Employee $employee): bool
    {
        return $employee->isOwnedBy($actor) || $actor->can(PermissionName::EmployeesViewAll->value);
    }

    public function viewDocuments(User $actor, Employee $employee): bool
    {
        return $employee->isOwnedBy($actor) || $actor->can(PermissionName::DocumentsView->value);
    }

    /** People hand in their own documents; HR checks each one before it counts. */
    public function submitDocuments(User $actor, Employee $employee): bool
    {
        return $employee->isOwnedBy($actor) && ! $employee->trashed() && $employee->employment_status->isCurrent();
    }

    /** Nobody adds to or removes from their own file. */
    public function manageDocuments(User $actor, Employee $employee): bool
    {
        return $actor->can(PermissionName::DocumentsManage->value)
            && ! $employee->trashed() && ! $employee->isOwnedBy($actor);
    }
}
