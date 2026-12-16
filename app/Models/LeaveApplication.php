<?php

namespace App\Models;

use App\Models\Concerns\HasReference;
use App\Enums\LeaveStatus;
use App\Enums\PermissionName;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

// Status and decision columns change only through LeaveService.
class LeaveApplication extends Model
{
    use HasReference;

    public const REFERENCE_PREFIX = 'LV';

    use SoftDeletes;

    protected $fillable = ['leave_type_id', 'start_date', 'end_date', 'starts_midday', 'ends_midday', 'reason'];

    protected $attributes = [
        'leave_policy_id' => null, 'days' => 0, 'reason' => null, 'status' => 'draft', 'current_step' => null,
        'attachment_path' => null, 'attachment_name' => null, 'submitted_at' => null, 'decided_at' => null,
        'cancelled_at' => null, 'cancelled_by' => null, 'cancel_reason' => null, 'deleted_at' => null,
        'starts_midday' => false, 'ends_midday' => false, 'original_end_date' => null, 'original_ends_midday' => null,
        'original_days' => null, 'recalled_at' => null, 'recalled_by' => null, 'recall_reason' => null,
        'applied_by' => null, 'amended_at' => null, 'amended_by' => null, 'amend_reason' => null,
    ];

    protected function casts(): array
    {
        return [
            'start_date' => 'date:Y-m-d', 'end_date' => 'date:Y-m-d', 'days' => 'float',
            'status' => LeaveStatus::class, 'current_step' => 'integer',
            'submitted_at' => 'datetime', 'decided_at' => 'datetime', 'cancelled_at' => 'datetime',
            'starts_midday' => 'boolean', 'ends_midday' => 'boolean', 'original_end_date' => 'date:Y-m-d',
            'original_ends_midday' => 'boolean', 'original_days' => 'float', 'recalled_at' => 'datetime',
            'applied_by' => 'integer', 'amended_at' => 'datetime',
        ];
    }

    /**
     * Own applications; everything for HR; assigned and departmental staff for
     * approvers. Drafts are private to their owner.
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        $ownId = $user->employee?->id ?? 0;

        $query->where(function (Builder $query) use ($user, $ownId) {
            $query->where($query->qualifyColumn('employee_id'), $ownId)
                ->orWhere(function (Builder $query) use ($user) {
                    $query->where($query->qualifyColumn('status'), '!=', LeaveStatus::Draft->value)
                        ->whereHas('employee', fn (Builder $employees) => $employees->leaveVisibleTo($user));
                });
        });
    }

    /**
     * Whether two applications share any half day. Leave ending at midday does
     * not clash with leave starting at midday on the same date.
     */
    public function sharesTimeWith(self $other): bool
    {
        [$from, $to] = $this->halfDaySpan();
        [$otherFrom, $otherTo] = $other->halfDaySpan();

        return $from <= $otherTo && $otherFrom <= $to;
    }

    /** First and last half day covered, as sortable keys. @return array{0: string, 1: string} */
    private function halfDaySpan(): array
    {
        return [
            $this->start_date->format('Y-m-d').($this->starts_midday ? '/2' : '/1'),
            $this->end_date->format('Y-m-d').($this->ends_midday ? '/1' : '/2'),
        ];
    }

    public function isOwnedBy(User $user): bool
    {
        return $this->employee->user_id !== null && $this->employee->user_id === $user->id;
    }

    public static function seesEverything(User $user): bool
    {
        return $user->canAny([
            PermissionName::LeaveViewAll->value,
            PermissionName::LeaveApproveHr->value,
            PermissionName::LeaveOverride->value,
        ]);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withTrashed();
    }

    public function leaveType(): BelongsTo
    {
        return $this->belongsTo(LeaveType::class);
    }

    public function policy(): BelongsTo
    {
        return $this->belongsTo(LeavePolicy::class, 'leave_policy_id');
    }

    public function recaller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recalled_by');
    }

    /** Who entered it, when HR applied on the employee's behalf. */
    public function enteredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'applied_by');
    }

    public function amender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'amended_by');
    }

    /** Whether this user entered it for someone else. */
    public function wasEnteredBy(User $user): bool
    {
        return $this->applied_by !== null && $this->applied_by === $user->id;
    }

    public function approvals(): HasMany
    {
        return $this->hasMany(LeaveApproval::class)->orderBy('sequence');
    }
}
