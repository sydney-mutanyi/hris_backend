<?php

namespace App\Models;

use App\Enums\PermissionName;
use App\Models\Concerns\HasReference;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/** A course, certificate or licence. Status and review columns change only through TrainingService. */
class TrainingRecord extends Model
{
    use HasReference;
    use SoftDeletes;

    public const REFERENCE_PREFIX = 'TRN';

    public const KINDS = ['course', 'certification', 'licence', 'workshop', 'other'];

    public const STATUSES = ['pending', 'verified', 'rejected'];

    protected $fillable = ['title', 'provider', 'kind', 'completed_on', 'expires_on', 'certificate_number', 'notes'];

    protected $attributes = [
        'status' => 'pending', 'provider' => null, 'completed_on' => null, 'expires_on' => null,
        'certificate_number' => null, 'notes' => null, 'certificate_path' => null, 'certificate_name' => null,
        'reviewed_by' => null, 'reviewed_at' => null, 'review_note' => null,
    ];

    protected function casts(): array
    {
        return [
            'completed_on' => 'date:Y-m-d', 'expires_on' => 'date:Y-m-d', 'reviewed_at' => 'datetime',
        ];
    }

    /** Own records, or everyone's for those who may view all training. */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        if (! $user->can(PermissionName::TrainingView->value)) {
            $query->whereHas('employee', fn (Builder $q) => $q->where('user_id', $user->id));
        }
    }

    public function isOwnedBy(User $user): bool
    {
        return $this->employee->user_id !== null && $this->employee->user_id === $user->id;
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withTrashed();
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
