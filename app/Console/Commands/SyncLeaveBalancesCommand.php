<?php

namespace App\Console\Commands;

use App\Enums\EmploymentStatus;
use App\Models\Employee;
use App\Services\Leave\BalanceService;
use App\Services\Leave\LeaveCalendar;
use Illuminate\Console\Command;
use Throwable;

class SyncLeaveBalancesCommand extends Command
{
    protected $signature = 'leave:sync-balances';

    protected $description = 'Post accruals and carry-over now due for current employees';

    public function handle(BalanceService $balances, LeaveCalendar $calendar): int
    {
        $year = $calendar->yearOf($calendar->today());
        $failed = 0;

        Employee::query()->whereIn('employment_status', EmploymentStatus::currentValues())
            ->chunkById(100, function ($employees) use ($balances, $year, &$failed) {
                foreach ($employees as $employee) {
                    try {
                        $balances->syncAll($employee, $year);
                    } catch (Throwable $e) {
                        report($e);
                        $failed++;
                    }
                }
            });

        $this->info("Leave balances synchronised. Failures: {$failed}.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
