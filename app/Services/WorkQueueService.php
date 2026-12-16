<?php

namespace App\Services;

use App\Enums\PermissionName as P;
use App\Models\Contract;
use App\Models\EmployeeCase;
use App\Models\HrRequest;
use App\Models\LeaveApplication;
use App\Models\PerformanceReview;
use App\Models\ProfileChangeRequest;
use App\Models\TrainingRecord;
use App\Models\User;
use App\Services\Leave\ApproverResolver;
use App\Services\Performance\ReviewerResolver;
use Illuminate\Database\Eloquent\Builder;

/**
 * Everything waiting for this person to act on for other people, across
 * modules, in one place. Each list uses the same rules as its own page, so it
 * never shows more than that page would. Their own leave, reviews and requests
 * are not here: those are their own business, under "Me".
 */
class WorkQueueService
{
    /** Items shown per list; the count is always the full number. */
    private const SHOWN = 5;

    public function __construct(
        private readonly ApproverResolver $approvers,
        private readonly ReviewerResolver $reviewers,
        private readonly ExpiryService $expiry,
    ) {}

    /** @return array{total: int, sections: list<array>} */
    public function for(User $user, bool $countOnly = false): array
    {
        $sections = array_values(array_filter([
            $this->leave($user, $countOnly),
            $this->reviews($user, $countOnly),
            $this->contractRecommendations($user, $countOnly),
            $this->contractDecisions($user, $countOnly),
            $this->profileChanges($user, $countOnly),
            $this->hrRequests($user, $countOnly),
            $this->training($user, $countOnly),
            $this->incidents($user, $countOnly),
        ]));

        return ['total' => array_sum(array_column($sections, 'count')), 'sections' => $sections];
    }

    private function leave(User $user, bool $countOnly): ?array
    {
        if (! $user->canAny([P::LeaveApproveAssigned->value, P::LeaveApproveHr->value, P::LeaveOverride->value])) {
            return null;
        }

        $ids = $this->approvers->awaiting($user);

        return $this->section('leave', 'Leave to approve', '/leave/approvals', count($ids), $countOnly, fn () => LeaveApplication::query()
            ->whereKey($ids)->with('employee', 'leaveType')->orderBy('start_date')->limit(self::SHOWN)->get()
            ->map(fn (LeaveApplication $a) => [
                'title' => $a->employee->full_name,
                'detail' => "{$a->leaveType->name}, {$a->start_date->format('j M')} to {$a->end_date->format('j M Y')}",
                'link' => "/leave/{$a->reference()}",
            ]));
    }

    private function reviews(User $user, bool $countOnly): ?array
    {
        if (! $user->canAny([P::PerformanceAssess->value, P::PerformanceManage->value])) {
            return null;
        }

        $ids = $this->reviewers->awaiting($user);

        return $this->section('reviews', 'Reviews waiting for you', '/performance/reviews', count($ids), $countOnly, fn () => PerformanceReview::query()
            ->whereKey($ids)->with('employee', 'cycle')->orderBy('id')->limit(self::SHOWN)->get()
            ->map(fn (PerformanceReview $r) => [
                'title' => $r->employee->full_name,
                'detail' => "{$r->cycle->name}: {$r->stage->label()}",
                'link' => "/performance/reviews/{$r->reference()}",
            ]));
    }

    /** Heads recommend renewal for their own people. */
    private function contractRecommendations(User $user, bool $countOnly): ?array
    {
        if (! $user->can(P::ContractsRecommend->value) || $user->employee === null) {
            return null;
        }

        $query = fn () => $this->endingSoon(Contract::query()->visibleTo($user))
            ->where('employee_id', '!=', $user->employee->id)
            ->whereNull('recommendation')->whereNull('decision');

        return $this->contracts('contract_recommendations', 'Contracts to recommend on', $query, $countOnly);
    }

    /** HR decides renewals once the head has had their say, or when time is short. */
    private function contractDecisions(User $user, bool $countOnly): ?array
    {
        if (! $user->can(P::ContractsManage->value)) {
            return null;
        }

        $own = $user->employee?->id ?? 0;
        $query = fn () => $this->endingSoon(Contract::query()->visibleTo($user))
            ->where('employee_id', '!=', $own)->whereNull('decision');

        return $this->contracts('contract_decisions', 'Contract renewals to decide', $query, $countOnly);
    }

    private function profileChanges(User $user, bool $countOnly): ?array
    {
        if (! $user->can(P::EmployeesViewSensitive->value)) {
            return null;
        }

        $query = fn () => ProfileChangeRequest::query()->where('status', 'pending')
            ->whereHas('employee', fn (Builder $q) => $q->visibleTo($user)
                ->where(fn (Builder $o) => $o->whereNull('user_id')->orWhere('user_id', '!=', $user->id)));

        return $this->section('profile_changes', 'Personal detail changes', '/employees/detail-changes', $query()->count(), $countOnly,
            fn () => $query()->with('employee')->oldest('id')->limit(self::SHOWN)->get()
                ->map(fn (ProfileChangeRequest $r) => [
                    'title' => $r->employee->full_name, 'detail' => 'Asked to change personal details',
                    'link' => '/employees/detail-changes',
                ]));
    }

    private function hrRequests(User $user, bool $countOnly): ?array
    {
        if (! $user->can(P::RequestsProcess->value)) {
            return null;
        }

        $query = fn () => HrRequest::query()->visibleTo($user)->where('status', 'open')
            ->whereHas('employee', fn (Builder $q) => $q->where(fn (Builder $o) => $o
                ->whereNull('user_id')->orWhere('user_id', '!=', $user->id)));

        return $this->section('hr_requests', 'New HR requests', '/requests', $query()->count(), $countOnly,
            fn () => $query()->with('employee')->oldest('id')->limit(self::SHOWN)->get()
                ->map(fn (HrRequest $r) => [
                    'title' => $r->employee->full_name, 'detail' => $r->subject, 'link' => "/requests/{$r->reference()}",
                ]));
    }

    private function training(User $user, bool $countOnly): ?array
    {
        if (! $user->can(P::TrainingManage->value)) {
            return null;
        }

        $query = fn () => TrainingRecord::query()->where('status', 'pending')
            ->whereHas('employee', fn (Builder $q) => $q->where(fn (Builder $o) => $o
                ->whereNull('user_id')->orWhere('user_id', '!=', $user->id)));

        return $this->section('training', 'Training to verify', '/training', $query()->count(), $countOnly,
            fn () => $query()->with('employee')->oldest('id')->limit(self::SHOWN)->get()
                ->map(fn (TrainingRecord $r) => [
                    'title' => $r->employee->full_name, 'detail' => $r->title,
                    'link' => "/employees/{$r->employee->reference()}?tab=training",
                ]));
    }

    /** Reported incidents HR has not yet opened or set aside. No names: the list is all HR needs. */
    private function incidents(User $user, bool $countOnly): ?array
    {
        if (! $user->can(P::CasesManage->value)) {
            return null;
        }

        $query = fn () => EmployeeCase::query()->visibleTo($user)->where('status', 'reported');

        return $this->section('incidents', 'Incidents reported', '/cases', $query()->count(), $countOnly,
            fn () => $query()->with('employee')->oldest('id')->limit(self::SHOWN)->get()
                ->map(fn (EmployeeCase $c) => [
                    'title' => $c->employee->full_name, 'detail' => "Reported {$c->created_at->format('j M Y')}",
                    'link' => "/cases/{$c->reference()}",
                ]));
    }

    private function endingSoon(Builder $query): Builder
    {
        return $query->where('status', 'active')->whereDate('end_date', '<=',
            $this->expiry->today()->addDays(max($this->expiry->warningDays()))->toDateString());
    }

    private function contracts(string $key, string $label, callable $query, bool $countOnly): ?array
    {
        return $this->section($key, $label, '/contracts', $query()->count(), $countOnly,
            fn () => $query()->with('employee')->orderBy('end_date')->limit(self::SHOWN)->get()
                ->map(fn (Contract $c) => [
                    'title' => $c->employee->full_name, 'detail' => "Ends {$c->end_date->format('j M Y')}",
                    'link' => "/contracts/{$c->reference()}",
                ]));
    }

    /** A section is shown to everyone entitled to it, even when empty, so "nothing waiting" is visible. */
    private function section(string $key, string $label, string $link, int $count, bool $countOnly, callable $items): array
    {
        return [
            'key' => $key, 'label' => $label, 'link' => $link, 'count' => $count,
            'items' => $countOnly || $count === 0 ? [] : $items()->values()->all(),
        ];
    }
}
