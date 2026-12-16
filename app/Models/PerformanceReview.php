<?php

namespace App\Models;

use App\Models\Concerns\HasReference;
use App\Enums\PermissionName;
use App\Enums\ReviewStage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One person's review in one cycle. The stage changes only through ReviewService. */
class PerformanceReview extends Model
{
    use HasReference;

    public const REFERENCE_PREFIX = 'REV';

    // Every column is set deliberately by the workflow, never from request data.
    protected $fillable = [];

    protected $attributes = [
        'stage' => 'planning', 'return_reason' => null,
        'self_summary' => null, 'self_score' => null, 'self_submitted_by' => null, 'self_submitted_at' => null,
        'supervisor_summary' => null, 'supervisor_score' => null, 'supervisor_submitted_by' => null,
        'supervisor_submitted_at' => null, 'head_comment' => null, 'head_submitted_by' => null,
        'head_submitted_at' => null, 'hr_comment' => null, 'final_score' => null, 'final_rating' => null,
        'finalised_by' => null, 'finalised_at' => null,
    ];

    protected function casts(): array
    {
        return [
            'stage' => ReviewStage::class,
            'self_score' => 'float', 'supervisor_score' => 'float', 'final_score' => 'float',
            'self_submitted_at' => 'datetime', 'supervisor_submitted_at' => 'datetime',
            'head_submitted_at' => 'datetime', 'finalised_at' => 'datetime',
        ];
    }

    public static function seesEverything(User $user): bool
    {
        return $user->canAny([PermissionName::PerformanceViewAll->value, PermissionName::PerformanceManage->value]);
    }

    /**
     * Everything for HR. Otherwise a person's own reviews, and for assessors
     * those of their direct reports and the departments they head.
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        if (self::seesEverything($user)) {
            return;
        }

        $own = $user->employee;

        $query->whereHas('employee', fn (Builder $employees) => $employees->where(function (Builder $q) use ($user, $own) {
            $q->where('user_id', $user->id);

            if ($own === null || ! $own->employment_status->isCurrent()
                || ! $user->can(PermissionName::PerformanceAssess->value)) {
                return;
            }

            $q->orWhere('manager_id', $own->id);
            $headed = Department::where('head_employee_id', $own->id)->pluck('id')->all();

            if ($headed !== []) {
                $q->orWhereIn('department_id', Department::withDescendants($headed));
            }
        }));
    }

    public function isOwnedBy(User $user): bool
    {
        return $this->employee->isOwnedBy($user);
    }

    public function cycle(): BelongsTo
    {
        return $this->belongsTo(PerformanceCycle::class, 'performance_cycle_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withTrashed();
    }

    public function objectives(): HasMany
    {
        return $this->hasMany(PerformanceObjective::class)->orderBy('position')->orderBy('id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(PerformanceEvent::class)->orderBy('id');
    }

    public function selfSubmitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'self_submitted_by');
    }

    public function supervisorSubmitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'supervisor_submitted_by');
    }

    public function headSubmitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'head_submitted_by');
    }

    public function finaliser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'finalised_by');
    }
}
