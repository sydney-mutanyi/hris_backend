<?php

namespace App\Services\Leave;

use App\Models\Employee;
use App\Models\LeavePolicy;
use Carbon\CarbonImmutable;

class PolicyResolver
{
    /** The most specific policy of this type that covers the employee on the date. */
    public function resolve(Employee $employee, int $leaveTypeId, CarbonImmutable $on): ?LeavePolicy
    {
        $date = $on->toDateString();
        $joined = CarbonImmutable::parse($employee->joined_on->toDateString());

        return LeavePolicy::query()
            ->with('steps')
            ->where('leave_type_id', $leaveTypeId)
            ->whereDate('effective_from', '<=', $date)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $date))
            ->get()
            ->filter(fn (LeavePolicy $p) => $p->employment_type === null
                || $p->employment_type === $employee->employment_type->value)
            ->filter(fn (LeavePolicy $p) => $p->gender === null
                || mb_strtolower(trim((string) $employee->gender)) === mb_strtolower(trim($p->gender)))
            ->filter(fn (LeavePolicy $p) => $joined->addMonthsNoOverflow($p->min_service_months)->lte($on))
            ->sortByDesc(fn (LeavePolicy $p) => [
                ($p->employment_type !== null ? 2 : 0) + ($p->gender !== null ? 1 : 0),
                $p->effective_from->getTimestamp(),
                $p->id,
            ])
            ->first();
    }
}
