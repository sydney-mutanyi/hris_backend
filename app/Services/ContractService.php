<?php

namespace App\Services;

use App\Enums\PermissionName;
use App\Models\Contract;
use App\Models\Department;
use App\Models\Employee;
use App\Models\User;
use App\Notifications\AppNotification;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Contract terms and renewal decisions. Nothing here ever changes anyone's
 * employment status: ending employment stays a deliberate, separate action.
 * The employee record mirrors the dates of the contract in force.
 */
class ContractService
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly Notifier $notifier,
    ) {}

    public function today(): CarbonImmutable
    {
        return CarbonImmutable::parse(now(config('app.org_timezone'))->toDateString());
    }

    public function createDraft(User $actor, Employee $employee, array $data): Contract
    {
        return DB::transaction(function () use ($actor, $employee, $data) {
            $employee = $this->lockEmployee($employee->id);

            if (! $employee->employment_status->isCurrent()) {
                $this->fail('employee', 'Contracts can only be prepared for current employees.');
            }

            $contract = new Contract($data);
            $contract->forceFill(['employee_id' => $employee->id, 'created_by' => $actor->id]);
            $this->ensureDocumentBelongs($contract);
            $contract->save();
            $this->record($contract, 'drafted', null, $actor);

            return $contract;
        });
    }

    public function update(User $actor, Contract $contract, array $data): Contract
    {
        return DB::transaction(function () use ($actor, $contract, $data) {
            $contract = $this->lock($contract);

            if ($contract->status === 'cancelled') {
                $this->fail('contract', 'A cancelled contract is kept as it is.');
            }

            // Once in force the agreed terms stand; only the paperwork may be completed.
            if ($contract->status !== 'draft') {
                $data = array_intersect_key($data, array_flip(['notice_period_days', 'employee_document_id', 'notes']));
            }

            $contract->fill($data);
            $this->ensureDocumentBelongs($contract);
            $this->ensureIssuedWordingStillTrue($contract);

            if ($contract->isDirty()) {
                $contract->save();
                $this->record($contract, 'edited', null, $actor);
            }

            return $contract;
        });
    }

    /** Removes a draft. Returns true when it had been issued and is kept as cancelled instead. */
    public function delete(User $actor, Contract $contract): bool
    {
        return DB::transaction(function () use ($actor, $contract) {
            $contract = $this->lock($contract);

            if ($contract->status !== 'draft') {
                $this->fail('contract', 'Only a draft can be deleted.');
            }

            return $this->discard($contract, $actor, 'Draft dropped by HR');
        });
    }

    /** Puts a draft into force now, or schedules it if it starts later. */
    public function activate(User $actor, Contract $contract): Contract
    {
        return DB::transaction(function () use ($actor, $contract) {
            $employee = $this->lockEmployee($contract->employee_id);
            $contract = $this->lock($contract);

            if ($contract->status !== 'draft') {
                $this->fail('contract', 'This contract is already in force or closed.');
            }

            if (! $employee->employment_status->isCurrent()) {
                $this->fail('contract', 'The employee is no longer current.');
            }

            if ($contract->end_date && $contract->end_date->toDateString() < $this->today()->toDateString()) {
                $this->fail('end_date', 'The contract has already ended. Check the dates.');
            }

            $this->ensureNoOverlap($contract);

            // Wording that was started must be finished, or taken off, before signing off.
            if ($contract->wording()->where('status', '!=', 'issued')->exists()) {
                $this->fail('contract', 'Issue the contract wording, or remove it, before activating.');
            }

            $future = $contract->start_date->toDateString() > $this->today()->toDateString();
            $contract->forceFill(['status' => $future ? 'upcoming' : 'active'])->save();
            $this->record($contract, $future ? 'scheduled' : 'activated', null, $actor);

            if (! $future) {
                $this->takeEffect($contract, $employee, $actor);
            }

            $this->notifier->send([$employee->user], new AppNotification('expiry', 'Contract recorded',
                $future ? 'A new contract has been scheduled for you.' : 'Your contract is now in force.',
                "/contracts/{$contract->reference()}"));

            return $contract;
        });
    }

    public function recommend(User $actor, Contract $contract, string $choice, ?string $comment): Contract
    {
        return DB::transaction(function () use ($actor, $contract, $choice, $comment) {
            $contract = $this->lock($contract);
            $this->ensureDecidable($contract);

            if ($contract->decision !== null) {
                $this->fail('recommendation', 'HR has already decided.');
            }

            $contract->forceFill([
                'recommendation' => $choice, 'recommendation_comment' => $comment,
                'recommended_by' => $actor->id, 'recommended_at' => now(),
            ])->save();
            $this->record($contract, 'recommended_'.$choice, $comment, $actor);

            $this->notifier->send($this->managers(), new AppNotification('expiry', 'Renewal recommendation',
                'A department head has made a contract recommendation.', "/contracts/{$contract->reference()}"));

            return $contract;
        });
    }

    /** Renewing prepares a draft for the following term; HR then completes and activates it. */
    public function decide(User $actor, Contract $contract, string $choice, ?string $comment): Contract
    {
        return DB::transaction(function () use ($actor, $contract, $choice, $comment) {
            $this->lockEmployee($contract->employee_id);
            $contract = $this->lock($contract);
            $this->ensureDecidable($contract);
            $renewal = $contract->renewal()->first();

            if ($renewal && $renewal->status !== 'draft') {
                $this->fail('decision', 'The renewal is already signed off, so the decision stands.');
            }

            $contract->forceFill([
                'decision' => $choice, 'decision_comment' => $comment,
                'decided_by' => $actor->id, 'decided_at' => now(),
            ])->save();
            $this->record($contract, 'decided_'.$choice, $comment, $actor);

            if ($choice === 'renew' && ! $renewal) {
                $this->prepareRenewal($actor, $contract);
            }

            if ($choice === 'do_not_renew' && $renewal) {
                $this->discard($renewal, $actor, 'Decided not to renew');
            }

            return $contract;
        });
    }

    /** Closes a contract early or confirms it has run out. */
    public function end(User $actor, Contract $contract, string $endedOn, string $reason): Contract
    {
        return DB::transaction(function () use ($actor, $contract, $endedOn, $reason) {
            $employee = $this->lockEmployee($contract->employee_id);
            $contract = $this->lock($contract);

            if (! in_array($contract->status, ['active', 'upcoming'], true)) {
                $this->fail('contract', 'Only a contract in force or scheduled can be ended.');
            }

            if ($contract->status === 'active' && $endedOn < $contract->start_date->toDateString()) {
                $this->fail('ended_on', 'The contract cannot end before it started.');
            }

            // A term cut short moves the end date on the employee record.
            $early = $contract->status === 'active'
                && ($contract->end_date === null || $endedOn < $contract->end_date->toDateString());

            $contract->forceFill(['status' => 'ended', 'ended_on' => $endedOn, 'end_reason' => $reason])->save();
            $this->record($contract, 'ended', $reason, $actor);

            if ($early) {
                $this->copyDates($employee, $contract->start_date, CarbonImmutable::parse($endedOn), $endedOn, 'Contract ended early', $actor);
            }

            if ($renewal = $contract->renewal()->where('status', 'draft')->first()) {
                $this->discard($renewal, $actor, 'The previous term was ended');
            }

            return $contract;
        });
    }

    /** Scheduled contracts whose start date has arrived. */
    public function activateDue(): int
    {
        $due = Contract::query()->where('status', 'upcoming')
            ->whereDate('start_date', '<=', $this->today()->toDateString())->orderBy('start_date')->pluck('id');

        foreach ($due as $id) {
            DB::transaction(function () use ($id) {
                $contract = Contract::lockForUpdate()->findOrFail($id);
                $employee = $this->lockEmployee($contract->employee_id);

                if ($contract->status !== 'upcoming' || ! $employee->employment_status->isCurrent()) {
                    return;
                }

                $contract->forceFill(['status' => 'active'])->save();
                $this->record($contract, 'activated', 'Start date reached', null);
                $this->takeEffect($contract, $employee, null);
            });
        }

        return $due->count();
    }

    /** Creates the first record for an employee entered with contract dates. */
    public function adopt(Employee $employee, ?User $actor): void
    {
        // Only the first record: an ended contract must never come back from old dates.
        if ($employee->contract_start_on === null
            || ! $employee->employment_status->isCurrent()
            || $this->hasHistory($employee)) {
            return;
        }

        $contract = new Contract([
            'contract_type' => $employee->employment_type->value,
            'start_date' => $employee->contract_start_on->format('Y-m-d'),
            'end_date' => $employee->contract_end_on?->format('Y-m-d'),
        ]);
        $contract->forceFill(['employee_id' => $employee->id, 'status' => 'active', 'created_by' => $actor?->id])->save();
        $this->record($contract, 'imported', 'Taken from the employee record', $actor);
    }

    /** Whether any contract has been signed off, whatever became of it. */
    public function hasHistory(Employee $employee): bool
    {
        return Contract::where('employee_id', $employee->id)->whereNotIn('status', Contract::UNSIGNED)->exists();
    }

    /** When employment ends, so does any contract; unsigned drafts are discarded. */
    public function closeFor(User $actor, Employee $employee, string $endedOn): void
    {
        $open = Contract::where('employee_id', $employee->id)->whereIn('status', ['draft', 'upcoming', 'active'])
            ->orderByDesc('id')->lockForUpdate()->get();

        foreach ($open as $contract) {
            if ($contract->status === 'draft') {
                $this->discard($contract, $actor, 'Employment ended');

                continue;
            }

            $contract->forceFill(['status' => 'ended', 'ended_on' => $endedOn, 'end_reason' => 'Employment ended'])->save();
            $this->record($contract, 'ended', 'Employment ended', $actor);
        }
    }

    /** @return Collection<int, User> people who decide on contracts */
    public function managers(): Collection
    {
        $users = User::permission(PermissionName::ContractsManage->value)->with('roles')->get();
        $regular = $users->reject(fn (User $u) => $u->isSuperAdministrator());

        // The system administrator is asked only when nobody else can act.
        return $regular->isNotEmpty() ? $regular : $users;
    }

    /** @return list<User> the heads of the employee's department and those above it */
    public function heads(Employee $employee): array
    {
        $users = [];
        $id = $employee->department_id;
        $seen = [];

        while ($id !== null && ! isset($seen[$id])) {
            $seen[$id] = true;
            $department = Department::with('head.user')->find($id);
            $user = $department?->head?->user;

            if ($user && $department->head_employee_id !== $employee->id
                && $user->can(PermissionName::ContractsRecommend->value)) {
                $users[] = $user;

                break;
            }

            $id = $department?->parent_id;
        }

        return $users;
    }

    /**
     * Gets rid of a draft. One that was ever issued is not deleted: somebody was
     * given it to read, so it is closed as cancelled with its copies.
     */
    private function discard(Contract $contract, User $actor, string $reason): bool
    {
        if (! $contract->issuedCopies()->exists()) {
            $this->audit->record('contract.draft_deleted', $contract, actor: $actor);
            $contract->delete();

            return false;
        }

        $open = $contract->issuedCopies()->whereNull('withdrawn_at')
            ->update(['withdrawn_at' => now(), 'withdrawn_by' => $actor->id]);
        $contract->wording()->delete();
        $previous = Contract::referenceFor($contract->previous_contract_id);
        // The earlier term is freed, so that another renewal can be prepared for it.
        $contract->forceFill(['status' => 'cancelled', 'previous_contract_id' => null, 'end_reason' => $reason])->save();
        $this->record($contract, 'cancelled', $previous ? "{$reason}. Prepared as the renewal of {$previous}" : $reason, $actor);

        if ($open > 0) {
            $this->notifier->send([$contract->employee()->with('user')->first()?->user], new AppNotification('expiry',
                'Contract withdrawn', 'The contract issued to you has been withdrawn.', '/'));
        }

        return true;
    }

    private function prepareRenewal(User $actor, Contract $contract): void
    {
        $start = CarbonImmutable::parse($contract->end_date->toDateString())->addDay();
        // The same length of term again, as a starting point.
        $length = (int) CarbonImmutable::parse($contract->start_date->toDateString())
            ->diffInDays($contract->end_date->toDateString());

        $renewal = new Contract([
            'contract_type' => $contract->contract_type,
            'start_date' => $start->toDateString(),
            'end_date' => $start->addDays($length)->toDateString(),
            'notice_period_days' => $contract->notice_period_days,
        ]);
        $renewal->forceFill([
            'employee_id' => $contract->employee_id,
            'previous_contract_id' => $contract->id,
            'created_by' => $actor->id,
        ])->save();
        $this->record($renewal, 'drafted', 'Renewal of the previous term', $actor);
    }

    /** Supersedes earlier terms and copies the dates to the employee record. */
    private function takeEffect(Contract $contract, Employee $employee, ?User $actor): void
    {
        $earlier = Contract::where('employee_id', $employee->id)->where('status', 'active')
            ->whereKeyNot($contract->id)->get();

        foreach ($earlier as $old) {
            $old->forceFill(['status' => 'renewed', 'ended_on' => $old->end_date])->save();
            $this->record($old, 'superseded', null, $actor);
        }

        $this->copyDates($employee, $contract->start_date, $contract->end_date,
            $contract->start_date->format('Y-m-d'), 'New contract in force', $actor);
    }

    private function copyDates(Employee $employee, DateTimeInterface $start, ?DateTimeInterface $end, string $effectiveOn, string $reason, ?User $actor): void
    {
        $format = fn ($date) => $date?->format('Y-m-d');
        $changes = [];

        foreach (['contract_start_on' => ['Contract start', $start],
            'contract_end_on' => ['Contract end', $end]] as $column => [$label, $value]) {
            if ($format($employee->{$column}) !== $format($value)) {
                $changes[$label] = ['from' => $format($employee->{$column}), 'to' => $format($value)];
            }
        }

        $employee->forceFill(['contract_start_on' => $start, 'contract_end_on' => $end])->save();

        if ($changes !== []) {
            $employee->histories()->create([
                'change_type' => 'details_changed', 'changes' => $changes,
                'effective_on' => $effectiveOn, 'reason' => $reason, 'changed_by' => $actor?->id,
            ]);
        }
    }

    private function ensureDecidable(Contract $contract): void
    {
        if ($contract->status !== 'active' || $contract->end_date === null) {
            $this->fail('contract', 'Renewal applies to a contract in force that has an end date.');
        }
    }

    /** Terms in force or scheduled may not cover the same days, except a renewal replacing its predecessor. */
    private function ensureNoOverlap(Contract $contract): void
    {
        $start = $contract->start_date->toDateString();
        $end = $contract->end_date?->toDateString();

        $clash = Contract::query()
            ->where('employee_id', $contract->employee_id)
            ->whereKeyNot($contract->id)
            ->whereIn('status', ['active', 'upcoming'])
            ->where(fn ($q) => $q->whereNull('end_date')->orWhereDate('end_date', '>=', $start))
            ->when($end, fn ($q) => $q->whereDate('start_date', '<=', $end))
            ->lockForUpdate()
            ->first();

        if ($clash) {
            $this->fail('start_date', 'These dates overlap another contract. End that contract first, or start after it.');
        }
    }

    /** Terms quoted in issued wording cannot change underneath it. */
    private function ensureIssuedWordingStillTrue(Contract $contract): void
    {
        // After signing, a notice period never recorded may still be filled in.
        $quoted = $contract->status === 'draft'
            ? ['contract_type', 'start_date', 'end_date', 'notice_period_days']
            : ($contract->getRawOriginal('notice_period_days') === null ? [] : ['notice_period_days']);
        $changed = array_values(array_intersect($quoted, array_keys($contract->getDirty())));

        if ($changed !== [] && $contract->wording()->where('status', 'issued')->exists()) {
            $this->fail($changed[0], $contract->status === 'draft'
                ? 'The issued wording quotes this. Withdraw the wording first.'
                : 'The signed wording quotes this, so it cannot change.');
        }
    }

    private function ensureDocumentBelongs(Contract $contract): void
    {
        if ($contract->employee_document_id !== null && $contract->isDirty('employee_document_id')
            && ! DB::table('employee_documents')->where('id', $contract->employee_document_id)
                ->where('employee_id', $contract->employee_id)->whereNull('deleted_at')->exists()) {
            $this->fail('employee_document_id', "Choose one of this employee's documents.");
        }
    }

    private function record(Contract $contract, string $event, ?string $comment, ?User $actor): void
    {
        $contract->events()->create(['event' => $event, 'comment' => $comment, 'user_id' => $actor?->id]);
        $this->audit->record("contract.{$event}", $contract, actor: $actor);
    }

    private function lock(Contract $contract): Contract
    {
        return Contract::lockForUpdate()->findOrFail($contract->id);
    }

    private function lockEmployee(int $id): Employee
    {
        return Employee::withTrashed()->lockForUpdate()->findOrFail($id);
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => [$message]]);
    }
}
