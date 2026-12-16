<?php

namespace App\Models;

use App\Models\Concerns\HasReference;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProfileChangeRequest extends Model
{
    use HasReference;

    public const REFERENCE_PREFIX = 'PCR';

    /** Personal details an employee may ask to change, with their labels. */
    public const FIELDS = [
        'personal_email' => 'Personal email',
        'personal_phone' => 'Personal phone',
        'residential_address' => 'Address',
        'nationality' => 'Nationality',
    ];

    protected $fillable = ['employee_id', 'changes', 'previous', 'note', 'requested_by'];

    protected $attributes = [
        'status' => 'pending', 'note' => null, 'decided_by' => null, 'decided_at' => null, 'decision_comment' => null,
    ];

    protected function casts(): array
    {
        return ['changes' => 'array', 'previous' => 'array', 'decided_at' => 'datetime'];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withTrashed();
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
