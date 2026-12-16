<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OffboardingTask extends Model
{
    public const LABELS = [
        'hr' => 'HR', 'manager' => 'Supervisor', 'department_head' => 'Department head', 'employee' => 'Employee',
    ];

    protected $fillable = ['title', 'category', 'assignee_type', 'equipment_id', 'due_on'];

    protected $attributes = [
        'status' => 'pending', 'equipment_id' => null, 'notes' => null, 'completed_by' => null, 'completed_at' => null,
    ];

    protected function casts(): array
    {
        return ['due_on' => 'date:Y-m-d', 'completed_at' => 'datetime'];
    }

    /** The person responsible, or null when the task rests with HR generally. */
    public function assignee(): ?User
    {
        $employee = $this->offboarding->employee;

        return match ($this->assignee_type) {
            'employee' => $employee->user,
            'manager' => $employee->manager?->user,
            'department_head' => $employee->department->head?->user,
            default => null,
        };
    }

    public function offboarding(): BelongsTo
    {
        return $this->belongsTo(Offboarding::class);
    }

    public function equipment(): BelongsTo
    {
        return $this->belongsTo(Equipment::class);
    }

    public function completer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by');
    }
}
