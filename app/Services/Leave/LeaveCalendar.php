<?php

namespace App\Services\Leave;

use App\Models\LeavePolicy;
use App\Models\PublicHoliday;
use App\Models\SystemSetting;
use Carbon\CarbonImmutable;

/** Working week, holidays and leave-year boundaries, all organisation settings. */
class LeaveCalendar
{
    /** Defaults used until HR changes them. ISO weekdays: Monday is 1. */
    public const DEFAULT_WORKING_DAYS = [1, 2, 3, 4, 5];

    public function today(): CarbonImmutable
    {
        return CarbonImmutable::parse(now(config('app.org_timezone'))->toDateString());
    }

    /** @return list<int> */
    public function workingDays(): array
    {
        return SystemSetting::read('leave.working_days', self::DEFAULT_WORKING_DAYS);
    }

    public function yearStartMonth(): int
    {
        return (int) SystemSetting::read('leave.year_start_month', 1);
    }

    /** A leave year is named after the calendar year in which it starts. */
    public function yearOf(CarbonImmutable $date): int
    {
        return $date->month >= $this->yearStartMonth() ? $date->year : $date->year - 1;
    }

    public function yearStart(int $year): CarbonImmutable
    {
        return CarbonImmutable::create($year, $this->yearStartMonth(), 1)->startOfDay();
    }

    public function yearEnd(int $year): CarbonImmutable
    {
        return $this->yearStart($year + 1)->subDay();
    }

    /** Days of leave used by an inclusive date range under a policy, in steps of a half. */
    public function countDays(
        CarbonImmutable $start,
        CarbonImmutable $end,
        LeavePolicy $policy,
        bool $startsMidday = false,
        bool $endsMidday = false,
    ): float {
        $working = $this->workingDays();
        $holidays = PublicHoliday::query()
            ->where('is_recurring', true)
            ->orWhereBetween('date', [$start->toDateString(), $end->toDateString()])
            ->get();
        $exact = $holidays->where('is_recurring', false)->mapWithKeys(fn ($h) => [$h->date->format('Y-m-d') => true]);
        $yearly = $holidays->where('is_recurring', true)->mapWithKeys(fn ($h) => [$h->date->format('m-d') => true]);

        $count = 0.0;

        for ($day = $start; $day->lte($end); $day = $day->addDay()) {
            if (! $policy->counts_non_working_days && ! in_array($day->dayOfWeekIso, $working, true)) {
                continue;
            }

            if (! $policy->counts_holidays
                && (isset($exact[$day->format('Y-m-d')]) || isset($yearly[$day->format('m-d')]))) {
                continue;
            }

            // A half is taken off only where that end of the range counts at all.
            $count += 1.0
                - ($startsMidday && $day->equalTo($start) ? 0.5 : 0.0)
                - ($endsMidday && $day->equalTo($end) ? 0.5 : 0.0);
        }

        return $count;
    }
}
