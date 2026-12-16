<?php

namespace App\Services\Leave;

use App\Enums\LeaveEntry;
use App\Models\Employee;
use App\Models\LeaveBalance;
use App\Models\LeavePolicy;
use App\Models\LeaveType;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class BalanceService
{
    public function __construct(
        private readonly LeaveCalendar $calendar,
        private readonly PolicyResolver $policies,
        private readonly LeaveLedger $ledger,
    ) {}

    /**
     * Returns the balance for a leave year, creating it and posting any accrual
     * or carry-over now due. Null when no policy covers the employee.
     */
    public function sync(Employee $employee, int $leaveTypeId, int $year): ?LeaveBalance
    {
        return DB::transaction(function () use ($employee, $leaveTypeId, $year) {
            // One writer per employee at a time.
            Employee::withTrashed()->whereKey($employee->id)->lockForUpdate()->first();

            $balance = LeaveBalance::query()
                ->where(['employee_id' => $employee->id, 'leave_type_id' => $leaveTypeId, 'leave_year' => $year])
                ->lockForUpdate()->first();
            $policy = $this->policyForYear($employee, $leaveTypeId, $year);

            // Existing balances stay as they are once nothing covers them.
            if (! $policy) {
                return $balance;
            }

            $limited = $policy->days_per_year !== null;
            $balance ??= LeaveBalance::create([
                'employee_id' => $employee->id, 'leave_type_id' => $leaveTypeId,
                'leave_year' => $year, 'is_limited' => $limited,
            ]);

            if ($balance->is_limited !== $limited) {
                $balance->forceFill(['is_limited' => $limited])->save();
            }

            // Entitlement of past years is settled and never recalculated.
            if ($year >= $this->calendar->yearOf($this->calendar->today())) {
                $target = $limited ? $this->entitlement($employee, $policy, $year) : 0.0;
                $this->ledger->post($balance, LeaveEntry::Entitlement, $target - $balance->entitled,
                    'Entitlement under leave policy');
            }

            $this->carryOver($balance, $policy, $employee);

            return $balance;
        }, attempts: 3);
    }

    /** @return list<LeaveBalance> every balance the employee currently has a right to */
    public function syncAll(Employee $employee, int $year): array
    {
        $balances = [];

        foreach (LeaveType::query()->orderBy('name')->get() as $type) {
            $balance = $type->is_active
                ? $this->sync($employee, $type->id, $year)
                : LeaveBalance::where(['employee_id' => $employee->id, 'leave_type_id' => $type->id, 'leave_year' => $year])->first();

            if ($balance) {
                $balances[] = $balance->setRelation('leaveType', $type);
            }
        }

        return $balances;
    }

    /** Days earned for the year as of today. */
    public function entitlement(Employee $employee, LeavePolicy $policy, int $year): float
    {
        $start = $this->calendar->yearStart($year);
        $end = $this->calendar->yearEnd($year);
        $joined = CarbonImmutable::parse($employee->joined_on->toDateString());

        if ($joined->gt($end)) {
            return 0.0;
        }

        $from = $joined->max($start);
        $days = (float) $policy->days_per_year;

        if ($policy->accrual_method === 'monthly') {
            // A month is earned once it has been completed.
            $until = $this->calendar->today()->min($end->addDay());
            $months = $until->gt($from) ? min(12, (int) floor($from->diffInMonths($until))) : 0;

            return round($days * $months / 12, 2);
        }

        if ($policy->prorate_first_year && $joined->gt($start)) {
            $remaining = (int) $from->diffInDays($end) + 1;
            $length = (int) $start->diffInDays($end) + 1;

            // Rounded to the nearest half day.
            return round($days * $remaining / $length * 2) / 2;
        }

        return $days;
    }

    private function policyForYear(Employee $employee, int $leaveTypeId, int $year): ?LeavePolicy
    {
        $start = $this->calendar->yearStart($year);
        $end = $this->calendar->yearEnd($year);
        $asOf = $this->calendar->today()->max($start)->min($end);

        // For a year not yet reached, someone may qualify only partway through it.
        return $this->policies->resolve($employee, $leaveTypeId, $asOf)
            ?? ($asOf->lt($end) && $year > $this->calendar->yearOf($this->calendar->today())
                ? $this->policies->resolve($employee, $leaveTypeId, $end)
                : null);
    }

    /** Applied once, after the new year has begun. */
    private function carryOver(LeaveBalance $balance, LeavePolicy $policy, Employee $employee): void
    {
        if ($balance->carry_over_processed_at !== null
            || $this->calendar->today()->lt($this->calendar->yearStart($balance->leave_year))) {
            return;
        }

        $previous = LeaveBalance::query()->where([
            'employee_id' => $employee->id,
            'leave_type_id' => $balance->leave_type_id,
            'leave_year' => $balance->leave_year - 1,
        ])->lockForUpdate()->first();

        if ($previous && $previous->is_limited && $policy->carry_over_max > 0) {
            $amount = min($policy->carry_over_max, max(0, $previous->available()));
            $this->ledger->post($balance, LeaveEntry::CarryOver, $amount,
                "Carried over from {$previous->leave_year}");
        }

        $balance->forceFill(['carry_over_processed_at' => now()])->save();
    }
}
