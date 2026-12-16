<?php

namespace App\Models;

use App\Enums\EmploymentStatus;
use App\Enums\PermissionName;
use App\Models\Concerns\HasReference;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Offboarding extends Model
{
    use HasReference;

    public const REFERENCE_PREFIX = 'EXT';

    /** The statuses a person can leave with. */
    public const EXIT_TYPES = [
        EmploymentStatus::Resigned, EmploymentStatus::Terminated,
        EmploymentStatus::Retired, EmploymentStatus::ContractEnded,
    ];

    /** Why people say they leave, asked in the exit interview. */
    public const LEAVING_REASONS = [
        'better_offer' => 'Better pay or offer elsewhere',
        'career_growth' => 'Career growth',
        'management' => 'Relationship with management',
        'work_environment' => 'Work environment or culture',
        'workload' => 'Workload or hours',
        'relocation' => 'Relocation',
        'personal' => 'Personal or family reasons',
        'studies' => 'Further studies',
        'retirement' => 'Retirement',
        'contract_end' => 'Contract came to an end',
        'dismissal' => 'Dismissal',
        'other' => 'Other',
    ];

    protected $fillable = ['employee_id', 'exit_type', 'notice_given_on', 'last_working_day', 'reason', 'raised_by_employee', 'created_by'];

    protected $attributes = [
        'status' => 'in_progress', 'exit_interview' => null, 'reason' => null, 'notice_given_on' => null,
        'raised_by_employee' => false, 'completed_by' => null, 'completed_at' => null,
    ];

    protected function casts(): array
    {
        return [
            'exit_type' => EmploymentStatus::class,
            'notice_given_on' => 'date:Y-m-d',
            'last_working_day' => 'date:Y-m-d',
            'exit_interview' => 'array',
            'raised_by_employee' => 'boolean',
            'completed_at' => 'datetime',
        ];
    }

    /** HR sees every exit; others see their own and those of people they supervise or head. */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        if ($user->can(PermissionName::OffboardingView->value)) {
            return;
        }

        $query->whereHas('employee', fn (Builder $e) => $e->withTrashed()->where(function (Builder $e) use ($user) {
            $e->where('user_id', $user->id)
                ->orWhereHas('manager', fn ($m) => $m->where('user_id', $user->id))
                ->orWhereHas('department.head', fn ($h) => $h->where('user_id', $user->id));
        }));
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withTrashed();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function completer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by');
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(OffboardingTask::class)->orderBy('due_on')->orderBy('id');
    }
}
