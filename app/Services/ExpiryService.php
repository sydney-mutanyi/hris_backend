<?php

namespace App\Services;

use App\Enums\EmploymentStatus;
use App\Enums\PermissionName;
use App\Models\Contract;
use App\Models\Employee;
use App\Models\EmployeeCase;
use App\Models\EmployeeDocument;
use App\Models\SystemSetting;
use App\Models\TrainingRecord;
use App\Models\User;
use App\Notifications\AppNotification;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** Contracts, probation periods and documents approaching or past their end date. */
class ExpiryService
{
    public const DEFAULT_DAYS = [90, 60, 30, 7];

    public function __construct(
        private readonly Notifier $notifier,
        private readonly ContractService $contracts,
    ) {}

    /** @return list<int> days before expiry at which to warn, largest first */
    public function warningDays(): array
    {
        return SystemSetting::read('expiry.alert_days', self::DEFAULT_DAYS);
    }

    public function today(): CarbonImmutable
    {
        return $this->contracts->today();
    }

    public function contractsEnding(int $withinDays): Builder
    {
        return $this->current()
            ->whereDate('contract_end_on', '>=', $this->today()->toDateString())
            ->whereDate('contract_end_on', '<=', $this->today()->addDays($withinDays)->toDateString())
            ->orderBy('contract_end_on');
    }

    /** People still employed although their contract has run out. */
    public function contractsOverdue(): Builder
    {
        return $this->current()
            ->whereDate('contract_end_on', '<', $this->today()->toDateString())
            ->orderBy('contract_end_on');
    }

    public function probationsEnding(int $withinDays): Builder
    {
        return $this->current()
            ->whereIn('probation_status', ['on_probation', 'extended'])
            ->whereDate('probation_end_on', '>=', $this->today()->toDateString())
            ->whereDate('probation_end_on', '<=', $this->today()->addDays($withinDays)->toDateString())
            ->orderBy('probation_end_on');
    }

    /** Latest versions only: a replaced document no longer matters. */
    public function documentsExpiring(int $withinDays): Builder
    {
        return EmployeeDocument::query()->verified()
            ->whereDoesntHave('replacement')
            ->whereHas('category')
            ->whereIn('employee_id', $this->current()->select('id'))
            ->whereDate('expires_on', '>=', $this->today()->toDateString())
            ->whereDate('expires_on', '<=', $this->today()->addDays($withinDays)->toDateString())
            ->orderBy('expires_on');
    }

    /**
     * Verified certificates of current staff. One renewed later under the same
     * title, with a later expiry date, takes its place.
     */
    public function trainingExpiring(int $withinDays): Builder
    {
        return TrainingRecord::query()
            ->where('status', 'verified')
            ->whereIn('employee_id', $this->current()->select('id'))
            ->whereDate('expires_on', '>=', $this->today()->toDateString())
            ->whereDate('expires_on', '<=', $this->today()->addDays($withinDays)->toDateString())
            ->whereNotExists(fn ($q) => $q->from('training_records as later')
                ->whereColumn('later.employee_id', 'training_records.employee_id')
                ->whereColumn('later.title', 'training_records.title')
                ->whereColumn('later.expires_on', '>', 'training_records.expires_on')
                ->where('later.status', 'verified')
                ->whereNull('later.deleted_at'))
            ->orderBy('expires_on');
    }

    /** Disciplinary warnings that lapse today. */
    public function warningsLapsing(): Builder
    {
        return EmployeeCase::query()
            ->whereDate('warning_expires_on', $this->today()->toDateString())
            ->where(fn ($q) => $q->whereNull('appeal_outcome')->orWhere('appeal_outcome', '!=', 'overturned'));
    }

    /** Sends each due warning once. Returns how many were sent. */
    public function sendDue(): int
    {
        // The day itself is always worth a warning.
        $thresholds = collect([...$this->warningDays(), 0])->unique()->sort()->values()->all();
        $furthest = max($thresholds);
        $sent = 0;
        $hr = $this->contracts->managers();

        foreach ($this->contractsEnding($furthest)->with('user', 'manager.user')->get() as $employee) {
            $sent += $this->warn('contract', $employee->id, $employee->contract_end_on->format('Y-m-d'), $thresholds,
                fn (string $date) => $this->tell($employee, $hr, 'Contract ending',
                    "The contract of {$employee->full_name} ends on {$date}.",
                    'Your contract is ending', "Your contract ends on {$date}."));
        }

        foreach ($this->contractsOverdue()->with('user', 'manager.user')->get() as $employee) {
            // Said once for each end date that passes without action.
            $sent += $this->warn('overdue', $employee->id, $employee->contract_end_on->format('Y-m-d'), [0],
                fn (string $date) => $this->tell($employee, $hr, 'Contract overdue',
                    "The contract of {$employee->full_name} ended on {$date} and they are still recorded as employed."));
        }

        foreach ($this->probationsEnding($furthest)->with('user', 'manager.user')->get() as $employee) {
            $sent += $this->warn('probation', $employee->id, $employee->probation_end_on->format('Y-m-d'), $thresholds,
                fn (string $date) => $this->tell($employee, $hr, 'Probation ending',
                    "The probation of {$employee->full_name} ends on {$date}."));
        }

        $documentStaff = User::permission(PermissionName::DocumentsManage->value)->get();

        foreach ($this->documentsExpiring($furthest)->with('category')->get() as $document) {
            $employee = Employee::with('user')->findOrFail($document->employee_id);
            $sent += $this->warn('document', $document->id, $document->expires_on->format('Y-m-d'), $thresholds,
                function (string $date) use ($document, $employee, $documentStaff) {
                    $this->notifier->send($documentStaff, new AppNotification('expiry', 'Document expiring',
                        "A {$document->category->name} of {$employee->full_name} expires on {$date}.",
                        "/employees/{$employee->reference()}"));

                    // Not for documents the employee cannot see.
                    if ($document->category->visible_to_employee) {
                        $this->notifier->send([$employee->user], new AppNotification('expiry', 'Your document is expiring',
                            "Your {$document->category->name} expires on {$date}.", '/my-record'));
                    }
                });
        }

        $trainingStaff = User::permission(PermissionName::TrainingManage->value)->get();

        foreach ($this->trainingExpiring($furthest)->with('employee.user')->get() as $record) {
            $employee = $record->employee;
            $sent += $this->warn('training', $record->id, $record->expires_on->format('Y-m-d'), $thresholds,
                function (string $date) use ($record, $employee, $trainingStaff) {
                    $this->notifier->send($trainingStaff->reject(fn (User $u) => $u->id === $employee->user_id),
                        new AppNotification('expiry', 'Certificate expiring',
                            "The {$record->title} of {$employee->full_name} expires on {$date}.",
                            "/employees/{$employee->reference()}?tab=training"));
                    $this->notifier->send([$employee->user], new AppNotification('expiry', 'Your certificate is expiring',
                        "Your {$record->title} expires on {$date}. Send HR the renewed certificate when you have it.",
                        '/my-record?tab=training'));
                });
        }

        $caseStaff = User::permission(PermissionName::CasesManage->value)->get();

        foreach ($this->warningsLapsing()->with('employee')->get() as $case) {
            // Only HR is told; the wording stays general because email may carry it.
            $sent += $this->warn('warning', $case->id, $case->warning_expires_on->format('Y-m-d'), [0],
                fn (string $date) => $this->notifier->send(
                    $caseStaff->reject(fn (User $u) => in_array($u->id, [$case->employee->user_id], true)),
                    new AppNotification('cases', 'Warning lapses today',
                        "A warning on record lapses on {$date}.", "/cases/{$case->reference()}")));
        }

        return $sent;
    }

    private function current(): Builder
    {
        return Employee::query()->whereIn('employment_status', EmploymentStatus::currentValues());
    }

    /** HR, the department head and the manager; optionally the person too. */
    private function tell(
        Employee $employee,
        iterable $hr,
        string $title,
        string $body,
        ?string $ownTitle = null,
        ?string $ownBody = null,
    ): void {
        $record = Contract::where('employee_id', $employee->id)->where('status', 'active')->first()?->reference();
        $link = $record ? "/contracts/{$record}" : "/employees/{$employee->reference()}";
        $heads = $this->contracts->heads($employee);

        $this->notifier->send(collect($hr)->concat($heads),
            new AppNotification('expiry', $title, $body, $link));

        // A manager without access to the contract is pointed at the team member.
        $manager = $employee->manager?->user;

        if ($manager && ! collect($hr)->concat($heads)->contains('id', $manager->id)) {
            $this->notifier->send([$manager],
                new AppNotification('expiry', $title, $body, "/employees/{$employee->reference()}"));
        }

        if ($ownTitle) {
            $this->notifier->send([$employee->user], new AppNotification('expiry', $ownTitle, $ownBody,
                $record ? "/contracts/{$record}" : '/my-record'));
        }
    }

    private function warn(string $type, int $id, string $date, array $thresholds, callable $send): int
    {
        $remaining = (int) $this->today()->diffInDays(CarbonImmutable::parse($date));
        // The nearest threshold already reached.
        $threshold = collect($thresholds)->first(fn (int $days) => $days >= $remaining);

        if ($threshold === null) {
            return 0;
        }

        return DB::transaction(function () use ($type, $id, $date, $threshold, $send) {
            $new = DB::table('expiry_alerts')->insertOrIgnore([
                'subject_type' => $type, 'subject_id' => $id,
                'expires_on' => $date, 'threshold_days' => $threshold,
            ]);

            if ($new === 0) {
                return 0;
            }

            $send(CarbonImmutable::parse($date)->format('j M Y'));

            return 1;
        });
    }
}
