<?php

namespace App\Services\Leave;

use App\Models\LeaveApplication;
use App\Models\User;
use App\Notifications\LeaveNotification;
use App\Services\Notifier;
use Carbon\CarbonImmutable;

/** Words and addresses leave messages. */
class LeaveNotifier
{
    public function __construct(private readonly ApproverResolver $approvers, private readonly Notifier $notifier) {}

    public function submitted(LeaveApplication $a): void
    {
        $by = $a->applied_by ? $a->enteredBy?->name : null;

        $this->applicant($a, 'submitted', 'Leave application submitted', $by
            ? "{$by} applied on your behalf for {$this->summary($a)}. It now goes for approval. Tell HR if it is not right."
            : "Your {$this->summary($a)} was submitted.");
    }

    public function amended(LeaveApplication $a, float $previousDays): void
    {
        $this->applicant($a, 'amended', 'Leave dates changed', sprintf(
            'HR changed your leave: it is now %s, %s day(s) instead of %s. Open it to read the reason.',
            $this->summary($a), $a->days, $previousDays,
        ));
    }

    public function reviewRequired(LeaveApplication $a): void
    {
        $users = $this->approvers->approvers($a->load('approvals', 'employee'))->pluck('user');

        $this->send($users->all(), 'review_required', 'Leave application requires review',
            "{$a->employee->full_name} applied for {$this->summary($a)}.", $a);
    }

    public function approved(LeaveApplication $a): void
    {
        $this->applicant($a, 'approved', 'Leave application approved', "Your {$this->summary($a)} was approved.");
    }

    public function rejected(LeaveApplication $a): void
    {
        $this->applicant($a, 'rejected', 'Leave application rejected',
            "Your {$this->summary($a)} was rejected. Open it to read the comment.");
    }

    public function cancelledByOther(LeaveApplication $a): void
    {
        $this->applicant($a, 'cancelled', 'Leave cancelled', "Your {$this->summary($a)} was cancelled.");
    }

    public function recalled(LeaveApplication $a, CarbonImmutable $back, bool $midday, float $restored): void
    {
        $this->applicant($a, 'recalled', 'Recalled from leave', sprintf(
            'You have been recalled from your %s. Return to work on %s%s. %s day(s) went back to your balance. Open it to read the reason.',
            mb_strtolower($a->leaveType->name), $back->format('j M Y'), $midday ? ' at midday' : '', $restored,
        ));
    }

    private function applicant(LeaveApplication $a, string $event, string $title, string $body): void
    {
        $user = $a->employee->user;

        if ($user?->is_active) {
            $this->send([$user], $event, $title, $body, $a);
        }
    }

    private function summary(LeaveApplication $a): string
    {
        return sprintf('%s from %s%s to %s%s', mb_strtolower($a->leaveType->name),
            $a->start_date->format('j M Y'), $a->starts_midday ? ' (midday)' : '',
            $a->end_date->format('j M Y'), $a->ends_midday ? ' (midday)' : '');
    }

    /** @param list<User> $users */
    private function send(array $users, string $event, string $title, string $body, LeaveApplication $a): void
    {
        $this->notifier->send($users, new LeaveNotification($event, $title, $body, $a->id));
    }
}
