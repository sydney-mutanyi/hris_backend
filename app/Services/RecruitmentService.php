<?php

namespace App\Services;

use App\Models\Candidate;
use App\Models\Employee;
use App\Models\Interview;
use App\Models\JobApplication;
use App\Models\JobVacancy;
use App\Models\User;
use App\Notifications\AppNotification;
use App\Support\PrivateFiles;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RecruitmentService
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly Notifier $notifier,
        private readonly EmployeeService $employees,
        private readonly OnboardingService $onboarding,
    ) {}

    public function setVacancyStatus(JobVacancy $vacancy, string $status): JobVacancy
    {
        return DB::transaction(function () use ($vacancy, $status) {
            $vacancy = JobVacancy::lockForUpdate()->findOrFail($vacancy->id);

            if (! in_array($status, JobVacancy::TRANSITIONS[$vacancy->status] ?? [], true)) {
                $this->fail('status', 'The vacancy cannot move to that status.');
            }

            if ($status === 'applications_open' && $vacancy->closes_on?->toDateString() < $this->today()
                && $vacancy->closes_on !== null) {
                $this->fail('status', 'Change the closing date before opening applications.');
            }

            $old = $vacancy->status;
            $vacancy->forceFill(['status' => $status])->save();
            $this->audit->record('vacancy.status_changed', $vacancy, ['status' => $old], ['status' => $status]);

            return $vacancy;
        });
    }

    /** @param array<string, mixed> $candidate details, matched to an existing person by email */
    public function apply(User $actor, JobVacancy $vacancy, array $candidate, string $appliedOn): JobApplication
    {
        return DB::transaction(function () use ($actor, $vacancy, $candidate, $appliedOn) {
            $vacancy = JobVacancy::lockForUpdate()->findOrFail($vacancy->id);

            if ($vacancy->status !== 'applications_open') {
                $this->fail('vacancy', 'This vacancy is not accepting applications.');
            }

            if ($vacancy->closes_on && $appliedOn > $vacancy->closes_on->toDateString()) {
                $this->fail('applied_on', 'This date is after applications closed.');
            }

            $person = Candidate::firstOrCreate(['email' => $candidate['email']], $candidate);

            if ($vacancy->applications()->where('candidate_id', $person->id)->exists()) {
                $this->fail('email', 'This person has already applied for this vacancy.');
            }

            $application = $vacancy->applications()->create(['candidate_id' => $person->id, 'applied_on' => $appliedOn]);
            $this->history($application, null, 'submitted', null, $actor);
            // No applicant details in the audit log.
            $this->audit->record('application.created', $application);

            return $application;
        });
    }

    public function move(User $actor, JobApplication $application, string $status, ?string $comment): JobApplication
    {
        return DB::transaction(function () use ($actor, $application, $status, $comment) {
            $application = $this->lock($application);

            if ($application->employee_id !== null) {
                $this->fail('status', 'This applicant has already been hired.');
            }

            if (! in_array($status, JobApplication::TRANSITIONS[$application->status], true)) {
                $this->fail('status', 'The application cannot move to that stage.');
            }

            $this->setStatus($application, $status, $comment, $actor);

            if ($status === 'rejected') {
                $application->interviews()->where('status', 'scheduled')->update(['status' => 'cancelled']);
            }

            return $application;
        });
    }

    /** @param list<int> $panelists */
    public function schedule(User $actor, JobApplication $application, array $data, array $panelists): Interview
    {
        return DB::transaction(function () use ($actor, $application, $data, $panelists) {
            $application = $this->lock($application);

            if (! in_array($application->status, ['shortlisted', 'interview_scheduled'], true)) {
                $this->fail('scheduled_at', 'Shortlist the applicant before scheduling an interview.');
            }

            $users = User::whereIn('id', $panelists)->where('is_active', true)->get();

            if ($users->count() !== count($panelists)) {
                $this->fail('panelists', 'Every panel member needs an active account.');
            }

            $interview = $application->interviews()->create([...$data, 'created_by' => $actor->id]);
            $interview->panelists()->sync($users->modelKeys());

            if ($application->status !== 'interview_scheduled') {
                $this->setStatus($application, 'interview_scheduled', null, $actor);
            }

            $this->audit->record('interview.scheduled', $interview);
            $this->notifier->send($users, new AppNotification('recruitment', 'Interview assigned',
                'You are on an interview panel. Open the interview for the date and place.',
                "/recruitment/interviews/{$interview->reference()}"));

            return $interview;
        });
    }

    /**
     * Turns a selected applicant into an employee and optionally starts onboarding.
     *
     * @param  list<int>  $templates
     */
    public function hire(User $actor, JobApplication $application, array $employee, ?string $accountEmail, array $templates, bool $temporaryPassword = false): Employee
    {
        return DB::transaction(function () use ($actor, $application, $employee, $accountEmail, $templates, $temporaryPassword) {
            $application = $this->lock($application);

            if ($application->status !== 'selected') {
                $this->fail('status', 'Only a selected applicant can be hired.');
            }

            if ($application->employee_id !== null) {
                $this->fail('status', 'This applicant has already been hired.');
            }

            $record = $this->employees->create($actor, $employee, $accountEmail, $temporaryPassword);
            $application->forceFill(['employee_id' => $record->id])->save();
            $this->audit->record('application.hired', $application, new: ['employee_id' => $record->id]);

            if ($templates !== []) {
                $this->onboarding->start($actor, $record, $templates, $record->joined_on->toDateString());
            }

            return $record;
        });
    }

    /** Removes an applicant's personal data while keeping anonymous recruitment history. */
    public function erase(User $actor, Candidate $candidate): void
    {
        $paths = DB::transaction(function () use ($actor, $candidate) {
            if ($candidate->applications()->whereNotNull('employee_id')->lockForUpdate()->exists()) {
                $this->fail('candidate', 'This person was hired; their data is part of the employee record.');
            }

            $paths = $candidate->documents()->pluck('path')->all();
            $candidate->documents()->delete();

            foreach ($candidate->applications()->get() as $application) {
                $application->histories()->update(['comment' => null]);

                // Nothing further can be done with it, so it no longer counts as open.
                if ($application->status !== 'rejected') {
                    $this->setStatus($application, 'rejected', null, $actor);
                }

                foreach ($application->interviews()->get() as $interview) {
                    $interview->feedback()->update(['comments' => null]);

                    if ($interview->status === 'scheduled') {
                        $interview->forceFill(['status' => 'cancelled'])->save();
                    }
                }
            }

            $candidate->forceFill([
                'first_name' => 'Erased', 'last_name' => 'Applicant',
                'email' => "erased-{$candidate->id}@invalid.example", 'phone' => null, 'source' => null,
                'erased_at' => now(),
            ])->save();
            $this->audit->record('candidate.erased', $candidate);

            return $paths;
        });

        // Files go only once the database change is certain.
        array_map(PrivateFiles::delete(...), $paths);
    }

    private function setStatus(JobApplication $application, string $status, ?string $comment, User $actor): void
    {
        $from = $application->status;
        $application->forceFill(['status' => $status])->save();
        $this->history($application, $from, $status, $comment, $actor);
        $this->audit->record('application.stage_changed', $application, ['status' => $from], ['status' => $status]);
    }

    private function history(JobApplication $application, ?string $from, string $to, ?string $comment, User $actor): void
    {
        $application->histories()->create([
            'from_status' => $from, 'to_status' => $to, 'comment' => $comment, 'changed_by' => $actor->id,
        ]);
    }

    private function lock(JobApplication $application): JobApplication
    {
        $application = JobApplication::lockForUpdate()->findOrFail($application->id);

        if ($application->candidate()->whereNotNull('erased_at')->exists()) {
            $this->fail('status', "This applicant's personal data has been erased.");
        }

        return $application;
    }

    private function today(): string
    {
        return now(config('app.org_timezone'))->toDateString();
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => [$message]]);
    }
}
