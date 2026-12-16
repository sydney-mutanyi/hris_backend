<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Totals derived from the ledger. Written only by LeaveLedger. */
class LeaveBalance extends Model
{
    protected $fillable = ['employee_id', 'leave_type_id', 'leave_year', 'is_limited'];

    protected $attributes = [
        'entitled' => 0, 'carried_over' => 0, 'adjusted' => 0, 'used' => 0, 'pending' => 0,
        'is_limited' => true, 'carry_over_processed_at' => null,
    ];

    protected function casts(): array
    {
        return [
            'leave_year' => 'integer', 'entitled' => 'float', 'carried_over' => 'float', 'adjusted' => 'float',
            'used' => 'float', 'pending' => 'float', 'is_limited' => 'boolean', 'carry_over_processed_at' => 'datetime',
        ];
    }

    public function available(): float
    {
        return round($this->entitled + $this->carried_over + $this->adjusted - $this->used - $this->pending, 2);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withTrashed();
    }

    public function leaveType(): BelongsTo
    {
        return $this->belongsTo(LeaveType::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(LeaveTransaction::class);
    }
}
