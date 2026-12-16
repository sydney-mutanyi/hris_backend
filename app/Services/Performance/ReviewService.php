<?php

namespace App\Services\Performance;

use App\Enums\ReviewStage;
use App\Models\Department;
use App\Models\PerformanceObjective;
use App\Models\PerformanceReview;
use App\Models\PerformanceTarget;
use App\Models\User;
use App\Notifications\AppNotification;
use App\Services\AuditLogger;
use App\Services\Notifier;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The only way a review moves: objectives, self-assessment, supervisor, head,
 * HR. Whoever holds a stage may send the review back with a reason; nobody
 * overwrites another person's ratings.
 */
class ReviewService
{
    public function __construct(
        private readonly ReviewerResolver $reviewers,
        private readonly AuditLogger $audit,
        private readonly Notifier $notifier,
    ) {}

    /** Replaces the objectives and KPIs while they are being set. */
    public function saveObjectives(User $actor, PerformanceReview $review, array $rows): PerformanceReview
    {
        return $this->change($actor, $review, [ReviewStage::Planning], function (PerformanceReview $review) use ($actor, $rows) {
            $existing = $review->objectives()->get()->keyBy('id');
            $targets = $this->targetsFor($review)->pluck('id')->all();
            $kept = [];

            foreach (array_values($rows) as $position => $row) {
                $id = $row['id'] ?? null;

                if ($id !== null && ! $existing->has($id)) {
                    $this->fail("objectives.{$position}.id", 'This objective is not part of the review.');
                }

                $target = $row['performance_target_id'] ?? null;

                if ($target !== null && ! in_array((int) $target, $targets, true)) {
                    $this->fail("objectives.{$position}.performance_target_id",
                        "Choose a target of this cycle for the employee's department.");
                }

                $objective = $id !== null ? $existing[$id] : new PerformanceObjective;
                $objective->fill([...Arr::except($row, 'id'), 'position' => $position]);
                $objective->performance_review_id = $review->id;
                $objective->save();
                $kept[] = $objective->id;
            }

            $review->objectives()->whereNotIn('id', $kept)->delete();
            $this->audit->record('performance.objectives_saved', $review, actor: $actor);
        });
    }

    /** Hands the agreed objectives to the employee. */
    public function release(User $actor, PerformanceReview $review): PerformanceReview
    {
        return $this->change($actor, $review, [ReviewStage::Planning], function (PerformanceReview $review) use ($actor) {
            $total = (int) $review->objectives()->sum('weight');

            if ($total !== 100) {
                $this->fail('objectives', "The weights must add up to 100%. They add up to {$total}%.");
            }

            $this->move($review, ReviewStage::Self, 'objectives_released', null, $actor);
        });
    }

    /**
     * Saves what the holder of the current stage has written, and passes the
     * review on when asked to. The employee and supervisor rate each objective.
     */
    public function assess(User $actor, PerformanceReview $review, ReviewStage $stage, array $data, bool $submit): PerformanceReview
    {
        $stages = [ReviewStage::Self, ReviewStage::Supervisor, ReviewStage::Head, ReviewStage::Hr];

        return $this->change($actor, $review, $stages, function (PerformanceReview $review) use ($actor, $stage, $data, $submit) {
            // A form filled in for one stage must never be applied to another.
            if ($stage !== $review->stage) {
                $this->fail('review', 'The review has moved on. Reload the page.');
            }

            match ($review->stage) {
                ReviewStage::Self => $this->selfAssessment($actor, $review, $data, $submit),
                ReviewStage::Supervisor => $this->supervisorAssessment($actor, $review, $data, $submit),
                ReviewStage::Head => $this->headReview($actor, $review, $data, $submit),
                ReviewStage::Hr => $this->finalise($actor, $review, $data, $submit),
            };
        });
    }

    /** Moves past a self-assessment that is not going to arrive. */
    public function skipSelf(User $actor, PerformanceReview $review, string $reason): PerformanceReview
    {
        return DB::transaction(function () use ($actor, $review, $reason) {
            $review = $this->lock($review);
            $this->ensureStage($review, [ReviewStage::Self]);

            if (! $this->mayManageSelfStage($review, $actor)) {
                throw new AuthorizationException;
            }

            $this->move($review, ReviewStage::Supervisor, 'self_skipped', $reason, $actor);

            return $review;
        });
    }

    public function sendBack(User $actor, PerformanceReview $review, string $reason): PerformanceReview
    {
        return DB::transaction(function () use ($actor, $review, $reason) {
            $review = $this->lock($review);
            $to = $this->previousStage($review);

            if ($to === null || ! $this->maySendBack($review, $actor)) {
                throw new AuthorizationException;
            }

            // Whatever was submitted from that stage onwards must be submitted again.
            if (in_array($to, [ReviewStage::Planning, ReviewStage::Self], true)) {
                $review->forceFill(['self_submitted_at' => null, 'self_submitted_by' => null, 'self_score' => null]);
            }

            if ($to !== ReviewStage::Head) {
                $review->forceFill([
                    'supervisor_submitted_at' => null, 'supervisor_submitted_by' => null, 'supervisor_score' => null,
                ]);
            }

            $review->forceFill(['head_submitted_at' => null, 'head_submitted_by' => null]);
            $this->move($review, $to, 'returned_to_'.$to->value, $reason, $actor);

            return $review;
        });
    }

    public function cancel(User $actor, PerformanceReview $review, string $reason): PerformanceReview
    {
        return DB::transaction(function () use ($actor, $review, $reason) {
            $review = $this->lock($review);

            if (! $review->stage->isOpen()) {
                $this->fail('review', 'The review is already closed.');
            }

            $this->discontinue($review, $reason, $actor);

            return $review;
        });
    }

    /** Cancels whatever is unfinished for someone leaving employment. */
    public function cancelFor(User $actor, int $employeeId): void
    {
        PerformanceReview::where('employee_id', $employeeId)->whereIn('stage', ReviewStage::openValues())
            ->lockForUpdate()->get()
            ->each(fn (PerformanceReview $r) => $this->discontinue($r, 'Employment ended', $actor));
    }

    public function discontinue(PerformanceReview $review, string $reason, User $actor): void
    {
        $review->forceFill(['stage' => ReviewStage::Cancelled, 'return_reason' => null])->save();
        $this->record($review, 'cancelled', $reason, $actor);
    }

    /** Whether the user may skip the self-assessment or reopen the objectives. */
    public function mayManageSelfStage(PerformanceReview $review, User $user): bool
    {
        if ($review->stage !== ReviewStage::Self) {
            return false;
        }

        $asSupervisor = clone $review;
        $asSupervisor->stage = ReviewStage::Supervisor;

        return $this->reviewers->actingAs($asSupervisor, $user) !== null;
    }

    public function maySendBack(PerformanceReview $review, User $user): bool
    {
        if ($this->previousStage($review) === null) {
            return false;
        }

        // Objectives are reopened by the supervisor or HR, not by the employee.
        return $review->stage === ReviewStage::Self
            ? $this->mayManageSelfStage($review, $user)
            : $this->reviewers->actingAs($review, $user) !== null;
    }

    public function previousStage(PerformanceReview $review): ?ReviewStage
    {
        return match ($review->stage) {
            ReviewStage::Self => ReviewStage::Planning,
            ReviewStage::Supervisor => ReviewStage::Self,
            ReviewStage::Head => ReviewStage::Supervisor,
            // Goes past the head step when nobody reviewed there.
            ReviewStage::Hr => $review->head_submitted_at ? ReviewStage::Head : ReviewStage::Supervisor,
            default => null,
        };
    }

    /** Targets an objective may support: this cycle's, for the employee's department or those above. */
    public function targetsFor(PerformanceReview $review): Collection
    {
        $departments = [];
        $id = $review->employee->department_id;

        while ($id !== null && ! in_array($id, $departments, true)) {
            $departments[] = $id;
            $id = Department::find($id)?->parent_id;
        }

        return PerformanceTarget::where('performance_cycle_id', $review->performance_cycle_id)
            ->whereIn('department_id', $departments)->orderBy('title')->get();
    }

    public function notifyHolders(PerformanceReview $review): void
    {
        [$title, $body] = match ($review->stage) {
            ReviewStage::Planning => ['Objectives to set', 'A performance review needs its objectives.'],
            ReviewStage::Self => ['Your self-assessment', 'Your performance review is ready for your self-assessment.'],
            ReviewStage::Supervisor => ['Performance review to assess', 'A performance review is waiting for your assessment.'],
            ReviewStage::Head => ['Performance review to check', 'A performance review is waiting for department review.'],
            ReviewStage::Hr => ['Performance review to finalise', 'A performance review is waiting for HR.'],
            ReviewStage::Completed => ['Performance review completed', 'Your performance review has been finalised.'],
            ReviewStage::Cancelled => [null, null],
        };

        if ($title === null) {
            return;
        }

        $recipients = $review->stage === ReviewStage::Completed
            ? [$review->employee->user()->first()]
            : $this->reviewers->expected($review);

        $this->notifier->send($recipients,
            new AppNotification('performance', $title, $body, "/performance/reviews/{$review->reference()}"));
    }

    public function record(PerformanceReview $review, string $event, ?string $comment, ?User $actor): void
    {
        $review->events()->create(['event' => $event, 'comment' => $comment, 'user_id' => $actor?->id]);
        $this->audit->record("performance.{$event}", $review, actor: $actor);
    }

    private function selfAssessment(User $actor, PerformanceReview $review, array $data, bool $submit): void
    {
        $this->rate($review, $data['items'] ?? [], 'self', $submit);
        $review->forceFill(['self_summary' => $data['summary'] ?? null]);

        if (! $submit) {
            $review->save();

            return;
        }

        $review->forceFill([
            'self_score' => $this->score($review, 'self_rating'),
            'self_submitted_by' => $actor->id, 'self_submitted_at' => now(),
        ]);
        $this->move($review, ReviewStage::Supervisor, 'self_submitted', null, $actor);
    }

    private function supervisorAssessment(User $actor, PerformanceReview $review, array $data, bool $submit): void
    {
        $this->rate($review, $data['items'] ?? [], 'supervisor', $submit);
        $review->forceFill(['supervisor_summary' => $data['summary'] ?? null]);

        if (! $submit) {
            $review->save();

            return;
        }

        $this->requireSummary($data, 'Summarise your assessment.');
        $review->forceFill([
            'supervisor_score' => $this->score($review, 'supervisor_rating'),
            'supervisor_submitted_by' => $actor->id, 'supervisor_submitted_at' => now(),
        ]);

        // With no other head to ask, the review goes straight to HR.
        if ($this->reviewers->head($review->employee, $actor->id) === null) {
            $this->record($review, 'supervisor_submitted', null, $actor);
            $this->move($review, ReviewStage::Hr, 'head_skipped', 'No separate department head is available', null);

            return;
        }

        $this->move($review, ReviewStage::Head, 'supervisor_submitted', null, $actor);
    }

    private function headReview(User $actor, PerformanceReview $review, array $data, bool $submit): void
    {
        $review->forceFill(['head_comment' => $data['summary'] ?? null]);

        if (! $submit) {
            $review->save();

            return;
        }

        $this->requireSummary($data, 'Add your comment on the assessment.');
        $review->forceFill(['head_submitted_by' => $actor->id, 'head_submitted_at' => now()]);
        $this->move($review, ReviewStage::Hr, 'head_submitted', null, $actor);
    }

    private function finalise(User $actor, PerformanceReview $review, array $data, bool $submit): void
    {
        $review->forceFill(['hr_comment' => $data['summary'] ?? null]);

        if (! $submit) {
            $review->save();

            return;
        }

        $score = $review->supervisor_score;
        $review->forceFill([
            'final_score' => $score,
            'final_rating' => $this->ratingFor($review->cycle->scale, $score),
            'finalised_by' => $actor->id, 'finalised_at' => now(),
        ]);
        $this->move($review, ReviewStage::Completed, 'finalised', null, $actor);
    }

    /** Writes one side's ratings, and checks they are complete on submission. */
    private function rate(PerformanceReview $review, array $items, string $side, bool $submit): void
    {
        $objectives = $review->objectives()->get()->keyBy('id');
        $allowed = array_column($review->cycle->scale, 'value');

        foreach (array_values($items) as $i => $item) {
            $objective = $objectives->get($item['id']);

            if (! $objective) {
                $this->fail("items.{$i}.id", 'This objective is not part of the review.');
            }

            $rating = isset($item['rating']) ? (int) $item['rating'] : null;

            if ($rating !== null && ! in_array($rating, $allowed, true)) {
                $this->fail("items.{$i}.rating", 'Choose a rating from the scale.');
            }

            $objective->forceFill(["{$side}_rating" => $rating, "{$side}_comment" => $item['comment'] ?? null]);

            if ($side === 'self') {
                $objective->forceFill(['result' => $item['result'] ?? null]);
            }

            $objective->save();
        }

        if ($submit && $objectives->contains(fn (PerformanceObjective $o) => $o->{"{$side}_rating"} === null)) {
            $this->fail('items', 'Rate every objective before submitting.');
        }
    }

    /** The ratings weighted by each objective's share. */
    private function score(PerformanceReview $review, string $column): float
    {
        return round($review->objectives()->get()
            ->sum(fn (PerformanceObjective $o) => $o->weight * $o->{$column}) / 100, 2);
    }

    /** The label of the level closest to the score; halves round up. */
    private function ratingFor(array $scale, ?float $score): ?string
    {
        if ($score === null) {
            return null;
        }

        $value = (int) round($score);

        return collect($scale)->firstWhere('value', $value)['label'] ?? null;
    }

    private function requireSummary(array $data, string $message): void
    {
        if (blank($data['summary'] ?? null)) {
            $this->fail('summary', $message);
        }
    }

    private function change(User $actor, PerformanceReview $review, array $stages, callable $apply): PerformanceReview
    {
        return DB::transaction(function () use ($actor, $review, $stages, $apply) {
            $review = $this->lock($review);
            $this->ensureStage($review, $stages);

            if ($this->reviewers->actingAs($review, $actor) === null) {
                throw new AuthorizationException;
            }

            $apply($review);

            return $review;
        });
    }

    private function ensureStage(PerformanceReview $review, array $stages): void
    {
        if ($review->cycle->status !== 'open' || ! in_array($review->stage, $stages, true)) {
            $this->fail('review', 'The review is not at a stage that allows this.');
        }
    }

    private function move(PerformanceReview $review, ReviewStage $to, string $event, ?string $comment, ?User $actor): void
    {
        $returned = str_starts_with($event, 'returned_');
        $review->forceFill(['stage' => $to, 'return_reason' => $returned ? $comment : null])->save();
        $this->record($review, $event, $comment, $actor);
        $this->notifyHolders($review);
    }

    private function lock(PerformanceReview $review): PerformanceReview
    {
        return PerformanceReview::with('cycle', 'employee')->lockForUpdate()->findOrFail($review->id);
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => [$message]]);
    }
}
