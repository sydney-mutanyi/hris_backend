<?php

namespace App\Services;

use App\Enums\PermissionName;
use App\Models\CaseEntry;
use App\Models\Employee;
use App\Models\EmployeeCase;
use App\Models\User;
use App\Notifications\AppNotification;
use App\Support\PrivateFiles;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Runs disciplinary cases and grievances. A disciplinary case is opened,
 * the employee is given notice, heard, and a decision is made that they may
 * appeal. A grievance is opened, may have a hearing, and is decided.
 *
 * Messages never carry the substance: email passes through outside services.
 * The audit log records steps and outcome codes, never the text.
 */
class CaseService
{
    private const LINK = '/cases/';

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly Notifier $notifier,
        private readonly ExpiryService $expiry,
    ) {}

    public function create(User $actor, string $type, Employee $employee, ?Employee $respondent, array $data): EmployeeCase
    {
        $this->ensureNotInvolved($actor, $employee, $respondent);

        if ($respondent && $respondent->id === $employee->id) {
            throw ValidationException::withMessages(['respondent_employee_id' => ['Choose someone other than the person who raised it.']]);
        }

        return DB::transaction(function () use ($actor, $type, $employee, $respondent, $data) {
            $case = new EmployeeCase($data);
            $case->forceFill([
                'type' => $type, 'employee_id' => $employee->id, 'respondent_employee_id' => $respondent?->id,
                'status' => 'open', 'opened_by' => $actor->id, 'opened_at' => now(),
            ])->save();
            $this->step($actor, $case, $type === 'grievance' ? 'Grievance recorded' : 'Case opened');
            $this->audit->record('case.opened', $case, new: ['type' => $type], actor: $actor);

            return $case;
        });
    }

    /** A manager reports an incident. HR decides whether it becomes a case. */
    public function report(User $actor, Employee $employee, array $data, ?UploadedFile $file): EmployeeCase
    {
        $stored = $file ? PrivateFiles::store($file, "cases/{$employee->id}") : null;

        try {
            return DB::transaction(function () use ($actor, $employee, $data, $stored) {
                $case = new EmployeeCase($data);
                $case->forceFill([
                    'type' => 'disciplinary', 'employee_id' => $employee->id,
                    'status' => 'reported', 'reported_by' => $actor->id,
                ])->save();

                $entry = new CaseEntry(['kind' => 'status', 'body' => 'Incident reported', 'visible_to_employee' => false]);
                $entry->forceFill([
                    'employee_case_id' => $case->id, 'user_id' => $actor->id,
                    'attachment_path' => $stored['path'] ?? null, 'attachment_name' => $stored['name'] ?? null,
                ])->save();

                $this->audit->record('case.reported', $case, actor: $actor);
                $this->notifier->send($this->staff($case, except: $actor), new AppNotification('cases',
                    'Incident reported', 'A manager reported an incident for HR to consider.', self::LINK.$case->reference()));

                return $case;
            });
        } catch (Throwable $e) {
            if ($stored) {
                PrivateFiles::delete($stored['path']);
            }

            throw $e;
        }
    }

    public function open(User $actor, EmployeeCase $case): EmployeeCase
    {
        return $this->change($actor, $case, ['reported'], function (EmployeeCase $case) use ($actor) {
            $case->forceFill(['status' => 'open', 'opened_by' => $actor->id, 'opened_at' => now()]);

            return 'Case opened';
        });
    }

    /** Not taken forward. After a notice, a decision of no action is used instead. */
    public function dismiss(User $actor, EmployeeCase $case, string $reason): EmployeeCase
    {
        return $this->change($actor, $case, ['reported', 'open'], function (EmployeeCase $case) use ($actor, $reason) {
            $case->forceFill([
                'status' => 'dismissed', 'close_reason' => $reason, 'closed_at' => now(), 'closed_by' => $actor->id,
            ]);

            return 'Not taken forward';
        });
    }

    public function issueNotice(User $actor, EmployeeCase $case, string $text, ?string $responseDue): EmployeeCase
    {
        $this->expectType($case, 'disciplinary', 'Only a disciplinary case has a notice.');
        $this->notBefore($responseDue, 'response_due_on', 'The response date cannot be in the past.');

        return $this->change($actor, $case, ['open'], function (EmployeeCase $case) use ($text, $responseDue) {
            $case->forceFill([
                'status' => 'notice_issued', 'notice_text' => $text, 'notice_issued_at' => now(),
                'response_due_on' => $responseDue,
            ]);

            return 'Notice issued to the employee';
        }, tellEmployee: true);
    }

    public function scheduleHearing(User $actor, EmployeeCase $case, string $at, ?string $location): EmployeeCase
    {
        // A fair hearing follows a notice of the allegations.
        $from = $case->type === 'disciplinary' ? ['notice_issued', 'hearing_scheduled'] : ['open', 'hearing_scheduled'];

        if ($case->type === 'disciplinary' && $case->status === 'open') {
            $this->fail('Issue a notice of the allegations before scheduling a hearing.');
        }

        // Typed as a local time where the organisation is.
        if (CarbonImmutable::parse($at, config('app.org_timezone'))->isPast()) {
            throw ValidationException::withMessages(['hearing_at' => ['The hearing must be in the future.']]);
        }

        return $this->change($actor, $case, $from, function (EmployeeCase $case) use ($at, $location) {
            $rescheduled = $case->hearing_at !== null;
            $case->forceFill(['status' => 'hearing_scheduled', 'hearing_at' => $at, 'hearing_location' => $location]);

            return $rescheduled ? 'Hearing rescheduled' : 'Hearing scheduled';
        }, tellEmployee: true);
    }

    public function decide(User $actor, EmployeeCase $case, string $outcome, string $text, ?string $warningUntil): EmployeeCase
    {
        $allowed = $case->type === 'disciplinary' ? EmployeeCase::DISCIPLINARY_OUTCOMES : EmployeeCase::GRIEVANCE_OUTCOMES;

        if (! in_array($outcome, $allowed, true)) {
            throw ValidationException::withMessages(['outcome' => ['That outcome does not apply to this kind of case.']]);
        }

        $warning = in_array($outcome, EmployeeCase::WARNINGS, true);

        if ($warning && ! $warningUntil) {
            throw ValidationException::withMessages(['warning_expires_on' => ['Give the date the warning lapses.']]);
        }

        if ($warning) {
            $this->notBefore($warningUntil, 'warning_expires_on', 'The warning must lapse after today.', strict: true);
        }

        $from = $case->type === 'disciplinary' ? ['notice_issued', 'hearing_scheduled'] : ['open', 'hearing_scheduled'];

        if ($case->type === 'disciplinary' && $case->status === 'open') {
            $this->fail('Issue a notice of the allegations before deciding. To drop the matter, choose Not taken forward.');
        }

        return $this->change($actor, $case, $from, function (EmployeeCase $case) use ($actor, $outcome, $text, $warning, $warningUntil) {
            $case->forceFill([
                'status' => 'decided', 'outcome' => $outcome, 'outcome_text' => $text,
                'warning_expires_on' => $warning ? $warningUntil : null,
                'decided_at' => now(), 'decided_by' => $actor->id,
            ]);

            return 'Decision recorded';
        }, tellEmployee: true, audit: ['outcome' => $outcome]);
    }

    /** The employee appeals a decision on their own disciplinary case. */
    public function appeal(User $actor, EmployeeCase $case, string $text): EmployeeCase
    {
        return DB::transaction(function () use ($actor, $case, $text) {
            $case = $this->lock($case);

            if ($case->type !== 'disciplinary' || ! $case->concerns($actor)) {
                abort(403);
            }

            $this->expectStatus($case, ['decided'], 'Only a decision can be appealed, and only once.');
            $case->forceFill(['status' => 'appealed', 'appeal_text' => $text, 'appealed_at' => now()])->save();
            $this->step($actor, $case, 'Appeal lodged by the employee', visible: true);
            $this->audit->record('case.appealed', $case, actor: $actor);
            $this->notifier->send($this->staff($case), new AppNotification('cases', 'Appeal lodged',
                'An employee appealed a decision.', self::LINK.$case->reference()));

            return $case;
        });
    }

    public function decideAppeal(User $actor, EmployeeCase $case, string $outcome, string $text): EmployeeCase
    {
        return $this->change($actor, $case, ['appealed'], function (EmployeeCase $case) use ($actor, $outcome, $text) {
            $case->forceFill([
                'status' => 'closed', 'appeal_outcome' => $outcome, 'appeal_outcome_text' => $text,
                'appeal_decided_at' => now(), 'appeal_decided_by' => $actor->id,
                'closed_at' => now(), 'closed_by' => $actor->id,
            ]);

            return 'Appeal decided';
        }, tellEmployee: true, audit: ['appeal_outcome' => $outcome]);
    }

    public function close(User $actor, EmployeeCase $case, ?string $reason): EmployeeCase
    {
        return $this->change($actor, $case, ['decided'], function (EmployeeCase $case) use ($actor, $reason) {
            $case->forceFill(['status' => 'closed', 'close_reason' => $reason, 'closed_at' => now(), 'closed_by' => $actor->id]);

            return 'Case closed';
        });
    }

    /**
     * A note by case staff (shared with the employee or not), or the employee's
     * written response to the notice.
     */
    public function addEntry(User $actor, EmployeeCase $case, ?string $body, ?UploadedFile $file, bool $shared): CaseEntry
    {
        $stored = $file ? PrivateFiles::store($file, "cases/{$case->employee_id}") : null;

        try {
            return DB::transaction(function () use ($actor, $case, $body, $stored, $shared) {
                $case = $this->lock($case);
                $byEmployee = $case->concerns($actor);

                if ($byEmployee) {
                    $this->expectStatus($case, ['notice_issued', 'hearing_scheduled'],
                        'Your response can be sent until a decision is made.');
                } elseif ($shared && ! $this->employeeSees($case)) {
                    $this->fail('The employee sees this case only once a notice is issued.');
                }

                $entry = new CaseEntry([
                    'kind' => $byEmployee ? 'response' : 'note', 'body' => $body,
                    'visible_to_employee' => $byEmployee || $shared,
                ]);
                $entry->forceFill([
                    'employee_case_id' => $case->id, 'user_id' => $actor->id,
                    'attachment_path' => $stored['path'] ?? null, 'attachment_name' => $stored['name'] ?? null,
                ])->save();

                $this->audit->record($byEmployee ? 'case.response_added' : 'case.note_added', $case,
                    new: ['shared' => $entry->visible_to_employee, 'file' => $stored !== null], actor: $actor);

                if ($byEmployee) {
                    $this->notifier->send($this->staff($case), new AppNotification('cases', 'Response received',
                        'An employee responded on a case.', self::LINK.$case->reference()));
                } elseif ($entry->visible_to_employee) {
                    $this->tellEmployee($case);
                }

                return $entry;
            });
        } catch (Throwable $e) {
            if ($stored) {
                PrivateFiles::delete($stored['path']);
            }

            throw $e;
        }
    }

    /** Whether the case is visible to the person it is about. */
    public function employeeSees(EmployeeCase $case): bool
    {
        return $case->type === 'disciplinary' && $case->notice_issued_at !== null;
    }

    /** What case staff may do next. @return list<string> */
    public function nextSteps(EmployeeCase $case): array
    {
        $disciplinary = $case->type === 'disciplinary';

        return match ($case->status) {
            'reported' => ['open', 'dismiss'],
            'open' => $disciplinary ? ['notice', 'dismiss'] : ['hearing', 'decide', 'dismiss'],
            'notice_issued' => ['hearing', 'decide'],
            'hearing_scheduled' => ['hearing', 'decide'],
            'decided' => ['close'],
            'appealed' => ['appeal_decision'],
            default => [],
        };
    }

    /** Locks the case, checks the status, applies the change and records it. */
    private function change(
        User $actor,
        EmployeeCase $case,
        array $from,
        callable $apply,
        bool $tellEmployee = false,
        array $audit = [],
    ): EmployeeCase {
        return DB::transaction(function () use ($actor, $case, $from, $apply, $tellEmployee, $audit) {
            $case = $this->lock($case);
            $this->ensureNotInvolved($actor, $case->employee, $case->respondent);
            $this->expectStatus($case, $from, 'The case is not at a stage where that can be done.');

            $old = $case->status;
            $label = $apply($case);
            $case->save();

            $this->step($actor, $case, $label, visible: $this->employeeSees($case));
            $this->audit->record('case.'.$case->status, $case, old: ['status' => $old],
                new: ['status' => $case->status, ...$audit], actor: $actor);

            if ($tellEmployee && $this->employeeSees($case)) {
                $this->tellEmployee($case);
            }

            return $case;
        }, attempts: 3);
    }

    private function step(User $actor, EmployeeCase $case, string $label, bool $visible = false): void
    {
        $entry = new CaseEntry(['kind' => 'status', 'body' => $label, 'visible_to_employee' => $visible]);
        $entry->forceFill(['employee_case_id' => $case->id, 'user_id' => $actor->id])->save();
    }

    private function tellEmployee(EmployeeCase $case): void
    {
        $this->notifier->send([$case->employee->user], new AppNotification('cases', 'Update from HR',
            'There is an update on a matter HR is handling with you. Sign in to read it.', self::LINK.$case->reference()));
    }

    /** Case managers, never anyone the case is about. @return iterable<User> */
    private function staff(EmployeeCase $case, ?User $except = null): iterable
    {
        $involved = array_filter([$case->employee?->user_id, $case->respondent?->user_id, $except?->id]);

        return User::permission(PermissionName::CasesManage->value)->where('is_active', true)->get()
            ->reject(fn (User $u) => in_array($u->id, $involved, true));
    }

    private function ensureNotInvolved(User $actor, Employee $employee, ?Employee $respondent): void
    {
        if ($employee->isOwnedBy($actor) || ($respondent && $respondent->isOwnedBy($actor))) {
            abort(403);
        }
    }

    private function lock(EmployeeCase $case): EmployeeCase
    {
        return EmployeeCase::with('employee.user', 'respondent')->lockForUpdate()->findOrFail($case->id);
    }

    private function expectType(EmployeeCase $case, string $type, string $message): void
    {
        if ($case->type !== $type) {
            $this->fail($message);
        }
    }

    private function expectStatus(EmployeeCase $case, array $statuses, string $message): void
    {
        if (! in_array($case->status, $statuses, true)) {
            $this->fail($message);
        }
    }

    private function notBefore(?string $date, string $field, string $message, bool $strict = false): void
    {
        if ($date === null) {
            return;
        }

        $today = $this->expiry->today()->toDateString();

        if ($strict ? $date <= $today : $date < $today) {
            throw ValidationException::withMessages([$field => [$message]]);
        }
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['case' => [$message]]);
    }
}
