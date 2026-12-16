<?php

namespace App\Services;

use App\Enums\EmploymentStatus;
use App\Models\Department;
use App\Models\Employee;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DepartmentService
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function save(Department $department, array $data): Department
    {
        return DB::transaction(function () use ($department, $data) {
            $creating = ! $department->exists;
            $department->fill($data);

            if ($department->isDirty('parent_id') && $department->parent_id !== null) {
                $this->ensureNoCycle($department, $department->parent_id);
            }

            if ($department->isDirty('head_employee_id') && $department->head_employee_id !== null) {
                $head = Employee::lockForUpdate()->find($department->head_employee_id);

                if (! $head || ! $head->employment_status->isCurrent()) {
                    throw ValidationException::withMessages([
                        'head_employee_id' => ['The department head must be a current employee.'],
                    ]);
                }
            }

            $old = array_intersect_key($department->getOriginal(), $department->getDirty());
            $new = $department->getDirty();
            $department->save();

            if ($new !== []) {
                $this->audit->record($creating ? 'department.created' : 'department.updated',
                    $department, $creating ? null : $old, $new);
            }

            return $department;
        }, attempts: 3);
    }

    public function setActive(Department $department, bool $active): Department
    {
        return DB::transaction(function () use ($department, $active) {
            if (! $active && $department->employees()
                ->whereIn('employment_status', EmploymentStatus::currentValues())->lockForUpdate()->exists()) {
                throw ValidationException::withMessages([
                    'is_active' => ['Move its current employees to another department first.'],
                ]);
            }

            if ($department->is_active !== $active) {
                $department->forceFill(['is_active' => $active])->save();
                $this->audit->record($active ? 'department.activated' : 'department.deactivated', $department);
            }

            return $department;
        });
    }

    /** Walks up from the proposed parent; meeting the department itself means a loop. */
    private function ensureNoCycle(Department $department, int $parentId): void
    {
        $seen = [];

        while ($parentId !== null) {
            if ($parentId === $department->id || isset($seen[$parentId])) {
                throw ValidationException::withMessages([
                    'parent_id' => ['A department cannot sit beneath itself.'],
                ]);
            }

            $seen[$parentId] = true;
            $parentId = Department::whereKey($parentId)->lockForUpdate()->value('parent_id');
        }
    }
}
