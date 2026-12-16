<?php

namespace App\Services\Leave;

use App\Enums\LeaveEntry;
use App\Models\LeaveBalance;
use Illuminate\Support\Facades\DB;

/** The only code that changes a leave balance, so every change leaves a trace. */
class LeaveLedger
{
    /** @param float $days signed effect on the column the entry belongs to */
    public function post(
        LeaveBalance $balance,
        LeaveEntry $type,
        float $days,
        ?string $reason = null,
        ?int $userId = null,
        ?int $applicationId = null,
    ): LeaveBalance {
        $days = round($days, 2);

        if ($days === 0.0) {
            return $balance;
        }

        return DB::transaction(function () use ($balance, $type, $days, $reason, $userId, $applicationId) {
            $locked = LeaveBalance::query()->lockForUpdate()->findOrFail($balance->id);
            $column = $type->column();

            $locked->forceFill([$column => round($locked->{$column} + $days, 2)])->save();
            $locked->transactions()->create([
                'leave_application_id' => $applicationId,
                'type' => $type,
                'days' => $days,
                'reason' => $reason,
                'created_by' => $userId,
            ]);

            $balance->setRawAttributes($locked->getAttributes(), sync: true);

            return $balance;
        });
    }
}
