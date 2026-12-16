<?php

namespace App\Services\Performance;

use App\Enums\EmploymentStatus;
use App\Enums\ReviewStage;
use App\Models\Department;
use App\Models\Employee;
use App\Models\PerformanceCycle;
use App\Models\PerformanceRatingLevel;
use App\Models\PerformanceReview;
use App\Models\User;
use App\Notifications\AppNotification;
use App\Services\AuditLogger;
use App\Services\Notifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Cycles are opened and closed by HR when it chooses; nothing is automatic. */
class CycleService
{
    public function __construct(
        private readonly ReviewService $reviews,
        private readonly AuditLogger $audit,
        private readonly Notifier $notifier,
    ) {}

    /**
     * Replaces the scale used by cycles opened from now on. Levels are numbered
     * from 1 in the order given, lowest first.
     *
     * @param  list<array{label: string, description?: ?string}>  $levels
     */
    public function saveScale(array $levels): void
    {
        DB::transaction(function () use ($levels) {
            $old = PerformanceRatingLevel::scale();
            PerformanceRatingLevel::query()->delete();

            foreach (array_values($levels) as $i => $level) {
                PerformanceRatingLevel::create([
                    'value' => $i + 1, 'label' => $level['label'], 'description' => $level['description'] ?? null,
                ]);
            }

            $this->audit->record('performance_scale.saved',
                old: ['levels' => array_column($old, 'label')],
                new: ['levels' => array_column($levels, 'label')]);
        });
    }

    public function save(User $actor, ?PerformanceCycle $cycle, array $data): PerformanceCycle
    {
        return DB::transaction(function () use ($actor, $cycle, $data) {
            if ($cycle) {
                $cycle = $this->lock($cycle);

                if ($cycle->status === 'closed') {
                    $this->fail('cycle', 'A closed cycle cannot be changed.');
                }
            } else {
                $cycle = new PerformanceCycle;
                $cycle->forceFill(['created_by' => $actor->id]);
            }

            $cycle->fill($data)->save();
            $this->audit->record('performance_cycle.saved', $cycle);

            return $cycle;
        });
    }

    public function delete(PerformanceCycle $cycle): void
    {
        DB::transaction(function () use ($cycle) {
            $cycle = $this->lock($cycle);

            if ($cycle->status !== 'draft') {
                $this->fail('cycle', 'Only a draft cycle can be deleted.');
            }

            $this->audit->record('performance_cycle.deleted', $cycle);
            $cycle->delete();
        });
    }

    /**
     * Starts a review for everyone currently employed, or only for the chosen
     * departments and those beneath them.
     *
     * @param  list<int>  $departments
     */
    public function open(User $actor, PerformanceCycle $cycle, array $departments): int
    {
        return DB::transaction(function () use ($actor, $cycle, $departments) {
            $cycle = $this->lock($cycle);

            if ($cycle->status !== 'draft') {
                $this->fail('cycle', 'This cycle has already been opened.');
            }

            $scale = PerformanceRatingLevel::scale();

            if (count($scale) < 2) {
                $this->fail('cycle', 'Set up the rating scale first.');
            }

            $employees = Employee::query()
                ->whereIn('employment_status', EmploymentStatus::currentValues())
                ->whereDate('joined_on', '<=', $cycle->ends_on->format('Y-m-d'))
                ->when($departments !== [], fn ($q) => $q
                    ->whereIn('department_id', Department::withDescendants($departments)))
                ->with('user')->get();

            if ($employees->isEmpty()) {
                $this->fail('department_ids', 'Nobody currently employed matches this selection.');
            }

            $cycle->forceFill(['status' => 'open', 'scale' => $scale, 'opened_at' => now()])->save();
            $employees->each(fn (Employee $e) => $this->start($actor, $cycle, $e));
            $this->audit->record('performance_cycle.opened', $cycle, new: ['reviews' => $employees->count()]);

            return $employees->count();
        });
    }

    public function addEmployee(User $actor, PerformanceCycle $cycle, Employee $employee): PerformanceReview
    {
        return DB::transaction(function () use ($actor, $cycle, $employee) {
            $cycle = $this->lock($cycle);

            if ($cycle->status !== 'open') {
                $this->fail('cycle', 'People can be added only while the cycle is open.');
            }

            if (! $employee->employment_status->isCurrent() || $employee->trashed()) {
                $this->fail('employee_id', 'Only current employees can be reviewed.');
            }

            if ($cycle->reviews()->where('employee_id', $employee->id)->exists()) {
                $this->fail('employee_id', 'This person already has a review in the cycle.');
            }

            return $this->start($actor, $cycle, $employee->load('user'));
        });
    }

    /** Closing with unfinished reviews cancels them, so it must be asked for. */
    public function close(User $actor, PerformanceCycle $cycle, bool $cancelUnfinished): void
    {
        DB::transaction(function () use ($actor, $cycle, $cancelUnfinished) {
            $cycle = $this->lock($cycle);

            if ($cycle->status !== 'open') {
                $this->fail('cycle', 'Only an open cycle can be closed.');
            }

            $unfinished = $cycle->reviews()->whereIn('stage', ReviewStage::openValues())->lockForUpdate()->get();

            if ($unfinished->isNotEmpty() && ! $cancelUnfinished) {
                $this->fail('cancel_unfinished',
                    "Reviews still unfinished: {$unfinished->count()}. Confirm that they should be cancelled.");
            }

            $unfinished->each(fn (PerformanceReview $r) => $this->reviews->discontinue($r, 'Cycle closed', $actor));
            $cycle->forceFill(['status' => 'closed', 'closed_at' => now()])->save();
            $this->audit->record('performance_cycle.closed', $cycle, new: ['cancelled' => $unfinished->count()]);
        });
    }

    private function start(User $actor, PerformanceCycle $cycle, Employee $employee): PerformanceReview
    {
        $review = new PerformanceReview;
        $review->forceFill(['performance_cycle_id' => $cycle->id, 'employee_id' => $employee->id])->save();
        $review->setRelation('cycle', $cycle)->setRelation('employee', $employee);
        $this->reviews->record($review, 'started', null, $actor);
        $this->reviews->notifyHolders($review);
        $this->notifier->send([$employee->user], new AppNotification('performance', 'Performance review started',
            'A performance review has been opened for you.', "/performance/reviews/{$review->reference()}"));

        return $review;
    }

    private function lock(PerformanceCycle $cycle): PerformanceCycle
    {
        return PerformanceCycle::lockForUpdate()->findOrFail($cycle->id);
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => [$message]]);
    }
}
