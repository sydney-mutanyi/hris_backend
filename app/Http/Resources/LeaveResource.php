<?php

namespace App\Http\Resources;

use App\Models\LeaveApplication;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Summary of an application, used in lists.
 *
 * @mixin LeaveApplication
 */
class LeaveResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'reference' => $this->reference(),
            'employee' => [
                'id' => $this->employee->id,
                'reference' => $this->employee->reference(),
                'full_name' => $this->employee->full_name,
                'employee_number' => $this->employee->employee_number,
                'department' => $this->employee->department->name,
            ],
            'leave_type' => ['id' => $this->leaveType->id, 'name' => $this->leaveType->name],
            'start_date' => $this->start_date->format('Y-m-d'),
            'end_date' => $this->end_date->format('Y-m-d'),
            'starts_midday' => $this->starts_midday,
            'ends_midday' => $this->ends_midday,
            'days' => $this->days,
            'recalled' => $this->recalled_at !== null,
            'entered_by_hr' => $this->applied_by !== null,
            'amended' => $this->amended_at !== null,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'submitted_at' => $this->submitted_at?->toIso8601String(),
        ];
    }
}
