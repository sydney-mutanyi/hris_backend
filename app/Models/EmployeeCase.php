<?php

namespace App\Models;

use App\Enums\PermissionName;
use App\Models\Concerns\HasReference;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A disciplinary case or a grievance. Never deleted; columns change only
 * through CaseService, and every step adds a history entry.
 */
class EmployeeCase extends Model
{
    use HasReference;

    public const REFERENCE_PREFIX = 'CAS';

    public const TYPES = ['disciplinary', 'grievance'];

    public const STATUSES = [
        'reported', 'open', 'notice_issued', 'hearing_scheduled', 'decided', 'appealed', 'closed', 'dismissed',
    ];

    public const DISCIPLINARY_OUTCOMES = [
        'no_action', 'counselling', 'verbal_warning', 'written_warning', 'final_warning', 'suspension', 'dismissal',
    ];

    public const GRIEVANCE_OUTCOMES = ['upheld', 'partly_upheld', 'not_upheld', 'resolved_informally'];

    /** Outcomes that stay on record until a date. */
    public const WARNINGS = ['verbal_warning', 'written_warning', 'final_warning'];

    public const APPEAL_OUTCOMES = ['upheld', 'varied', 'overturned'];

    protected $fillable = ['title', 'details', 'incident_on'];

    protected $attributes = [
        'respondent_employee_id' => null, 'incident_on' => null, 'reported_by' => null, 'opened_by' => null,
        'opened_at' => null, 'notice_text' => null, 'notice_issued_at' => null, 'response_due_on' => null,
        'hearing_at' => null, 'hearing_location' => null, 'outcome' => null, 'outcome_text' => null,
        'warning_expires_on' => null, 'decided_at' => null, 'decided_by' => null, 'appeal_text' => null,
        'appealed_at' => null, 'appeal_outcome' => null, 'appeal_outcome_text' => null, 'appeal_decided_at' => null,
        'appeal_decided_by' => null, 'close_reason' => null, 'closed_at' => null, 'closed_by' => null,
    ];

    protected function casts(): array
    {
        return [
            'title' => 'encrypted', 'details' => 'encrypted', 'notice_text' => 'encrypted',
            'outcome_text' => 'encrypted', 'appeal_text' => 'encrypted', 'appeal_outcome_text' => 'encrypted',
            'close_reason' => 'encrypted',
            'incident_on' => 'date:Y-m-d', 'response_due_on' => 'date:Y-m-d', 'warning_expires_on' => 'date:Y-m-d',
            'opened_at' => 'datetime', 'notice_issued_at' => 'datetime', 'hearing_at' => 'datetime',
            'decided_at' => 'datetime', 'appealed_at' => 'datetime', 'appeal_decided_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    /**
     * Case staff see every case except one about or involving themselves. An
     * employee sees their own disciplinary case once a notice has been issued.
     * Nobody else sees anything, including whoever reported it.
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        $own = $user->employee?->id ?? 0;
        $staff = $user->can(PermissionName::CasesView->value);

        $query->where(function (Builder $query) use ($own, $staff) {
            $query->where(fn (Builder $q) => $q->where('type', 'disciplinary')
                ->where('employee_id', $own)->whereNotNull('notice_issued_at'));

            if ($staff) {
                $query->orWhere(fn (Builder $q) => $q->where('employee_id', '!=', $own)
                    ->where(fn (Builder $r) => $r->whereNull('respondent_employee_id')
                        ->orWhere('respondent_employee_id', '!=', $own)));
            }
        });
    }

    /** Whether the user is the person this case is about (or who raised it). */
    public function concerns(User $user): bool
    {
        return $this->employee->user_id !== null && $this->employee->user_id === $user->id;
    }

    /** Whether the user handles it as case staff, rather than as the employee. */
    public function isHandledBy(User $user): bool
    {
        $own = $user->employee?->id;

        return $user->can(PermissionName::CasesView->value)
            && $this->employee_id !== $own
            && ($this->respondent_employee_id === null || $this->respondent_employee_id !== $own);
    }

    public function isFinished(): bool
    {
        return in_array($this->status, ['closed', 'dismissed'], true);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withTrashed();
    }

    public function respondent(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'respondent_employee_id')->withTrashed();
    }

    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_by');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function entries(): HasMany
    {
        return $this->hasMany(CaseEntry::class)->orderBy('id');
    }
}
