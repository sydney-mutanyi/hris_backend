<?php

namespace App\Models;

use App\Models\Concerns\HasReference;
use App\Enums\PermissionName;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HrRequest extends Model
{
    use HasReference;

    public const REFERENCE_PREFIX = 'REQ';

    public const TYPES = [
        'employment_confirmation', 'employment_letter', 'information_update', 'assistance', 'enquiry',
    ];

    public const STATUSES = ['open', 'in_progress', 'resolved', 'rejected', 'cancelled'];

    /** Changes HR may make. */
    public const TRANSITIONS = [
        'open' => ['in_progress', 'resolved', 'rejected'],
        'in_progress' => ['resolved', 'rejected'],
        'resolved' => ['in_progress'],
        'rejected' => ['in_progress'],
        'cancelled' => [],
    ];

    protected $fillable = ['type', 'subject', 'details'];

    protected $attributes = [
        'status' => 'open', 'attachment_path' => null, 'attachment_name' => null,
        'response_path' => null, 'response_name' => null, 'handled_by' => null, 'closed_at' => null,
    ];

    protected function casts(): array
    {
        return ['closed_at' => 'datetime'];
    }

    /** Own requests, or every request for those who process them. */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        if (! $user->can(PermissionName::RequestsProcess->value)) {
            $query->whereHas('employee', fn ($q) => $q->where('user_id', $user->id));
        }
    }

    public function isOpen(): bool
    {
        return in_array($this->status, ['open', 'in_progress'], true);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withTrashed();
    }

    public function handler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'handled_by');
    }

    public function comments(): HasMany
    {
        return $this->hasMany(HrRequestComment::class)->orderBy('id');
    }
}
