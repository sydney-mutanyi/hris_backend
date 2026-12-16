<?php

namespace App\Http\Resources;

use App\Models\Employee;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Work information only. Personal data is never part of lists.
 *
 * @mixin Employee
 */
class EmployeeListResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'reference' => $this->reference(),
            'employee_number' => $this->employee_number,
            'full_name' => $this->full_name,
            'employment_status' => $this->employment_status->value,
            'status_label' => $this->employment_status->label(),
            'employment_type' => $this->employment_type->value,
            'type_label' => $this->employment_type->label(),
            'department' => ['id' => $this->department->id, 'name' => $this->department->name],
            'designation' => ['id' => $this->designation->id, 'title' => $this->designation->title],
            'manager' => $this->manager
                ? ['id' => $this->manager->id, 'reference' => $this->manager->reference(), 'full_name' => $this->manager->full_name]
                : null,
            'joined_on' => $this->joined_on->format('Y-m-d'),
            'archived_at' => $this->deleted_at?->toIso8601String(),
        ];
    }
}
