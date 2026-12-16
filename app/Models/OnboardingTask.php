<?php

namespace App\Models;

use App\Enums\PermissionName;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OnboardingTask extends Model
{
    protected $table = 'employee_onboarding_tasks';

    protected $fillable = [
        'title', 'description', 'category', 'type', 'assignee_type', 'assignee_user_id', 'due_on',
    ];

    protected $attributes = [
        'status' => 'pending', 'description' => null, 'assignee_user_id' => null, 'notes' => null,
        'completed_by' => null, 'completed_at' => null,
    ];

    protected function casts(): array
    {
        return ['due_on' => 'date:Y-m-d', 'completed_at' => 'datetime'];
    }

    /**
     * Tasks the user is responsible for. Worked out at the time of asking, so a
     * new manager or head inherits what is outstanding.
     */
    public function scopeAssignedTo(Builder $query, User $user): void
    {
        $query->where(function (Builder $query) use ($user) {
            $query->where(fn (Builder $q) => $q->where('assignee_type', 'user')->where('assignee_user_id', $user->id))
                ->orWhere(fn (Builder $q) => $q->where('assignee_type', 'employee')
                    ->whereHas('onboarding.employee', fn ($e) => $e->where('user_id', $user->id)))
                ->orWhere(fn (Builder $q) => $q->where('assignee_type', 'manager')
                    ->whereHas('onboarding.employee.manager', fn ($e) => $e->where('user_id', $user->id)))
                ->orWhere(fn (Builder $q) => $q->where('assignee_type', 'department_head')
                    ->whereHas('onboarding.employee.department.head', fn ($e) => $e->where('user_id', $user->id)));

            if ($user->can(PermissionName::OnboardingManage->value)) {
                $query->orWhere('assignee_type', 'hr');
            }
        });
    }

    /** The person responsible, or null when the task rests with HR generally. */
    public function assignee(): ?User
    {
        $employee = $this->onboarding->employee;

        return match ($this->assignee_type) {
            'user' => User::find($this->assignee_user_id),
            'employee' => $employee->user,
            'manager' => $employee->manager?->user,
            'department_head' => $employee->department->head?->user,
            default => null,
        };
    }

    public function onboarding(): BelongsTo
    {
        return $this->belongsTo(Onboarding::class, 'employee_onboarding_id');
    }
}
