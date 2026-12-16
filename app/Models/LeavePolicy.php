<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LeavePolicy extends Model
{
    protected $fillable = [
        'leave_type_id', 'employment_type', 'gender', 'days_per_year', 'accrual_method', 'prorate_first_year',
        'carry_over_max', 'min_service_months', 'min_notice_days', 'max_consecutive_days',
        'counts_non_working_days', 'counts_holidays', 'effective_from', 'effective_to',
        'allows_half_days',
    ];

    protected $attributes = [
        'employment_type' => null, 'gender' => null, 'days_per_year' => null, 'accrual_method' => 'upfront',
        'prorate_first_year' => false, 'carry_over_max' => 0, 'min_service_months' => 0, 'min_notice_days' => 0,
        'max_consecutive_days' => null, 'counts_non_working_days' => false, 'counts_holidays' => false,
        'effective_to' => null, 'allows_half_days' => true,
    ];

    protected function casts(): array
    {
        return [
            'days_per_year' => 'float',
            'carry_over_max' => 'float',
            'prorate_first_year' => 'boolean',
            'min_service_months' => 'integer',
            'min_notice_days' => 'integer',
            'max_consecutive_days' => 'integer',
            'counts_non_working_days' => 'boolean',
            'counts_holidays' => 'boolean',
            'allows_half_days' => 'boolean',
            'effective_from' => 'date:Y-m-d',
            'effective_to' => 'date:Y-m-d',
        ];
    }

    public function leaveType(): BelongsTo
    {
        return $this->belongsTo(LeaveType::class);
    }

    public function steps(): HasMany
    {
        return $this->hasMany(LeavePolicyStep::class)->orderBy('sequence');
    }
}
