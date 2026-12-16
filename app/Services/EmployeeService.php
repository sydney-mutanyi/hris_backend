<?php

namespace App\Services;

use App\Enums\EmploymentStatus;
use App\Enums\PermissionName;
use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\User;
use App\Services\Leave\LeaveService;
use App\Services\Performance\ReviewService;
use BackedEnum;
use DateTimeInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EmployeeService
{
    /** Changes to these fields are written to employment history. */
    private const TRACKED = [
        'employment_type' => 'Employment type',
        'department_id' => 'Department',
        'designation_id' => 'Designation',
        'manager_id' => 'Reporting manager',
        'joined_on' => 'Date of joining',
        'contract_start_on' => 'Contract start',
        'contract_end_on' => 'Contract end',
        'probation_status' => 'Probation status',
        'probation_end_on' => 'Probation end',
        'work_location' => 'Work location',
    ];

    public function __construct(
        private readonly UserService $users,
        private readonly AuditLogger $audit,
        private readonly LeaveService $leave,
        private readonly OnboardingService $onboarding,
        private readonly ContractService $contracts,
        private readonly ReviewService $reviews,
        private readonly EmployeeAccountService $accounts,
    ) {}

    /**
     * Validation for the two contact lists. $presence is "present" when both
     * lists must be sent, or "sometimes" when either may be left out.
     */
    public static function contactRules(string $presence): array
    {
        $phone = ['string', 'max:30', 'regex:/^[0-9+()\-\s]+$/'];

        return [
            'emergency_contacts' => [$presence, 'array', 'max:5'],
            'emergency_contacts.*.name' => ['required', 'string', 'max:150'],
            'emergency_contacts.*.relationship' => ['required', 'string', 'max:80'],
            'emergency_contacts.*.phone' => ['required', ...$phone],
            'next_of_kin' => [$presence, 'array', 'max:5'],
            'next_of_kin.*.full_name' => ['required', 'string', 'max:150'],
            'next_of_kin.*.relationship' => ['required', 'string', 'max:80'],
            'next_of_kin.*.phone' => ['nullable', 'required_without:next_of_kin.*.email', ...$phone],
            'next_of_kin.*.email' => ['nullable', 'email', 'max:255'],
            'next_of_kin.*.address' => ['nullable', 'string', 'max:500'],
        ];
    }

    /** Replaces both contact lists; a null list is left as it is. */
    public function replaceContacts(Employee $employee, ?array $emergency, ?array $nextOfKin): void
    {
        DB::transaction(function () use ($employee, $emergency, $nextOfKin) {
            if ($emergency !== null) {
                $employee->emergencyContacts()->delete();
                foreach (array_values($emergency) as $index => $contact) {
                    $employee->emergencyContacts()->create([
                        ...array_intersect_key($contact, array_flip(['name', 'relationship', 'phone'])), 'priority' => $index + 1,
                    ]);
                }
            }

            if ($nextOfKin !== null) {
                $employee->nextOfKin()->delete();
                foreach ($nextOfKin as $contact) {
                    $employee->nextOfKin()->create([
                        ...array_intersect_key($contact, array_flip(['full_name', 'relationship', 'phone', 'email', 'address'])),
                        'type' => 'next_of_kin',
                    ]);
                }
            }

            $this->audit->record('employee.contacts_updated', $employee);
        });
    }

    /**
     * Every new record gets a sign-in account, except from an import, where
     * accounts are created afterwards in batches. Any temporary password issued
     * is left on the returned record for the caller to show once.
     *
     * @param  array<string, mixed>  $data  validated attributes
     */
    public function create(
        User $actor,
        array $data,
        ?string $accountEmail = null,
        bool $temporaryPassword = false,
        bool $withAccount = true,
        bool $linkOwnAccount = false,
        bool $startOnboarding = false,
    ): Employee {
        $generate = empty($data['employee_number']);

        // A generated number can collide with a simultaneous request; try again.
        for ($attempt = 1; ; $attempt++) {
            try {
                return DB::transaction(function () use ($actor, $data, $accountEmail, $temporaryPassword, $generate, $withAccount, $linkOwnAccount, $startOnboarding) {
                    // Only a new record can become one's own, so nobody takes over an existing person's file.
                    if ($linkOwnAccount && Employee::withTrashed()->where('user_id', $actor->id)->lockForUpdate()->exists()) {
                        throw ValidationException::withMessages(['link_own_account' => ['Your account is already linked to a staff record.']]);
                    }

                    $employee = new Employee($data);

                    if ($generate) {
                        $employee->employee_number = $this->nextNumber();
                    }

                    $this->ensureConsistent($employee);
                    $employee->save();
                    $this->contracts->adopt($employee, $actor);

                    $this->recordHistory($employee, 'hired', $this->describe($employee, array_keys(self::TRACKED), null),
                        $employee->joined_on->format('Y-m-d'), null, $actor);
                    $this->audit->record('employee.created', $employee, new: [
                        'employee_number' => $employee->employee_number,
                    ]);

                    if ($linkOwnAccount) {
                        $employee->forceFill(['user_id' => $actor->id])->save();
                        $this->audit->record('employee.own_record_linked', $employee, new: ['user_id' => $actor->id]);

                        return $employee;
                    }

                    if ($withAccount) {
                        $employee->issuedCredentials = $this->accounts->provision(
                            $actor, $employee, $accountEmail, $temporaryPassword,
                            disclose: $actor->can(PermissionName::EmployeesCreateAccount->value),
                        )['credentials'];
                    }

                    // After the account exists, so the new starter is told about their own tasks.
                    if ($startOnboarding) {
                        $this->onboarding->startForNewStarter($actor, $employee);
                    }

                    return $employee;
                });
            } catch (UniqueConstraintViolationException $e) {
                if (! $generate || $attempt >= 3) {
                    throw $e;
                }
            }
        }
    }

    public function update(User $actor, Employee $employee, array $data, string $effectiveOn, ?string $reason): Employee
    {
        return DB::transaction(function () use ($actor, $employee, $data, $effectiveOn, $reason) {
            $employee = Employee::lockForUpdate()->findOrFail($employee->id);
            $before = clone $employee;
            $employee->fill($data);
            $dirty = array_keys($employee->getDirty());

            if ($dirty === []) {
                return $employee;
            }

            $this->ensureConsistent($employee);

            // Once a contract record exists, it is the only way to change these dates.
            if (array_intersect($dirty, ['contract_start_on', 'contract_end_on']) !== []
                && $this->contracts->hasHistory($employee)) {
                throw ValidationException::withMessages([
                    'contract_end_on' => ['Change contract dates under Contracts.'],
                ]);
            }

            $tracked = array_values(array_intersect($dirty, array_keys(self::TRACKED)));
            $changes = $this->describe($employee, $tracked, $before);
            $employee->save();
            $this->contracts->adopt($employee, $actor);

            if ($changes !== []) {
                $this->recordHistory($employee, 'details_changed', $changes, $effectiveOn, $reason, $actor);
            }

            // Field names only: personal values do not belong in the audit log.
            $this->audit->record('employee.updated', $employee, new: ['fields' => $dirty]);

            return $employee;
        }, attempts: 3);
    }

    /** Moves one person under another manager (or none), recording who, when and why. */
    public function changeManager(User $actor, Employee $employee, ?int $managerId, string $effectiveOn, string $reason): Employee
    {
        if (($employee->manager_id === null ? null : (int) $employee->manager_id) === $managerId) {
            throw ValidationException::withMessages(['manager_id' => ['That is already the reporting manager.']]);
        }

        return $this->update($actor, $employee, ['manager_id' => $managerId], $effectiveOn, $reason);
    }

    public function changeStatus(
        User $actor,
        Employee $employee,
        EmploymentStatus $status,
        string $effectiveOn,
        string $reason,
        bool $deactivateAccount,
    ): Employee {
        return DB::transaction(function () use ($actor, $employee, $status, $effectiveOn, $reason, $deactivateAccount) {
            $employee = Employee::lockForUpdate()->findOrFail($employee->id);
            $previous = $employee->employment_status;

            if ($previous === $status) {
                throw ValidationException::withMessages(['employment_status' => ['The employee already has this status.']]);
            }

            if (! $status->isCurrent()) {
                $this->ensureNothingDependsOn($employee, 'employment_status');
            } elseif (! $previous->isCurrent()) {
                // Returning staff need an assignment that is still valid.
                $this->ensureConsistent($employee, force: true);
            }

            $employee->forceFill(['employment_status' => $status])->save();
            $this->recordHistory($employee, 'status_changed',
                ['Employment status' => ['from' => $previous->label(), 'to' => $status->label()]],
                $effectiveOn, $reason, $actor);
            $this->audit->record('employee.status_changed', $employee,
                ['employment_status' => $previous->value], ['employment_status' => $status->value]);

            if (! $status->isCurrent()) {
                $this->leave->cancelOpenFor($actor, $employee);
                $this->onboarding->cancelFor($employee);
                $this->contracts->closeFor($actor, $employee, $effectiveOn);
                $this->reviews->cancelFor($actor, $employee->id);
            }

            $account = $employee->user;

            if ($deactivateAccount && ! $status->isCurrent() && $account?->is_active) {
                if ($account->is($actor) || ! $actor->canManage($account)) {
                    throw ValidationException::withMessages([
                        'deactivate_account' => ['You are not allowed to deactivate this account. Ask a system administrator.'],
                    ]);
                }

                $this->users->setActive($account, false);
            }

            return $employee;
        }, attempts: 3);
    }

    public function archive(Employee $employee): void
    {
        DB::transaction(function () use ($employee) {
            $employee = Employee::lockForUpdate()->findOrFail($employee->id);

            if ($employee->employment_status->isCurrent()) {
                throw ValidationException::withMessages([
                    'employee' => ['Only former employees can be archived. Change the employment status first.'],
                ]);
            }

            $this->ensureNothingDependsOn($employee, 'employee');
            $employee->delete();
            $this->audit->record('employee.archived', $employee);
        });
    }

    public function restore(Employee $employee): Employee
    {
        return DB::transaction(function () use ($employee) {
            if ($employee->trashed()) {
                $employee->restore();
                $this->audit->record('employee.restored', $employee);
            }

            return $employee;
        });
    }

    private function nextNumber(): string
    {
        $prefix = config('hris.employee_number_prefix');

        $highest = Employee::withTrashed()
            ->where('employee_number', 'like', addcslashes($prefix, '%_\\').'%')
            ->lockForUpdate()
            ->pluck('employee_number')
            ->map(fn (string $number) => substr($number, strlen($prefix)))
            ->filter(fn (string $rest) => ctype_digit($rest))
            ->map(fn (string $rest) => (int) $rest)
            ->max() ?? 0;

        return $prefix.str_pad((string) ($highest + 1), 4, '0', STR_PAD_LEFT);
    }

    /** Rules that span more than one record. Only changed assignments are checked. */
    private function ensureConsistent(Employee $employee, bool $force = false): void
    {
        $errors = [];
        $new = ! $employee->exists || $force;

        if ($new || $employee->isDirty('department_id')) {
            if (! Department::whereKey($employee->department_id)->where('is_active', true)->lockForUpdate()->exists()) {
                $errors['department_id'] = ['Choose an active department.'];
            }
        }

        if ($new || $employee->isDirty(['designation_id', 'department_id'])) {
            $designation = Designation::lockForUpdate()->find($employee->designation_id);

            if (! $designation || (($new || $employee->isDirty('designation_id')) && ! $designation->is_active)) {
                $errors['designation_id'] = ['Choose an active designation.'];
            } elseif ($designation->department_id !== null && $designation->department_id !== (int) $employee->department_id) {
                $errors['designation_id'] = ['This designation belongs to a different department.'];
            }
        }

        if ($employee->manager_id !== null && ($new || $employee->isDirty('manager_id'))) {
            if ($message = $this->managerProblem($employee, (int) $employee->manager_id)) {
                $errors['manager_id'] = [$message];
            }
        }

        $start = $employee->contract_start_on;
        $end = $employee->contract_end_on;

        if ($start && $end && $end->lt($start)) {
            $errors['contract_end_on'] = ['The contract cannot end before it starts.'];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** Rejects self-reporting and loops by walking up the chain with row locks. */
    private function managerProblem(Employee $employee, int $managerId): ?string
    {
        if ($employee->exists && $managerId === $employee->id) {
            return 'An employee cannot report to themselves.';
        }

        $manager = Employee::lockForUpdate()->find($managerId);

        if (! $manager || ! $manager->employment_status->isCurrent()) {
            return 'The reporting manager must be a current employee.';
        }

        $seen = [];

        while ($manager !== null) {
            if (($employee->exists && $manager->id === $employee->id) || isset($seen[$manager->id])) {
                return 'This would create a circular reporting line.';
            }

            $seen[$manager->id] = true;
            $manager = $manager->manager_id
                ? Employee::withTrashed()->lockForUpdate()->find($manager->manager_id)
                : null;
        }

        return null;
    }

    private function ensureNothingDependsOn(Employee $employee, string $field): void
    {
        $problems = [];
        $reports = $employee->directReports()
            ->whereIn('employment_status', EmploymentStatus::currentValues())->count();

        if ($reports > 0) {
            $problems[] = "Reassign the {$reports} employee(s) who report to this person first.";
        }

        $headed = Department::where('head_employee_id', $employee->id)->pluck('name');

        if ($headed->isNotEmpty()) {
            $problems[] = 'Appoint another head for: '.$headed->implode(', ').'.';
        }

        if ($problems !== []) {
            throw ValidationException::withMessages([$field => $problems]);
        }
    }

    /**
     * Readable before/after values, so history still makes sense after renames.
     *
     * @param  list<string>  $fields
     */
    private function describe(Employee $employee, array $fields, ?Employee $before): array
    {
        $changes = [];

        foreach ($fields as $field) {
            $to = $this->readable($employee, $field);

            if ($before === null && $to === null) {
                continue;
            }

            $changes[self::TRACKED[$field]] = ['from' => $before ? $this->readable($before, $field) : null, 'to' => $to];
        }

        return $changes;
    }

    private function readable(Employee $employee, string $field): ?string
    {
        $value = $employee->getAttribute($field);

        return match (true) {
            $value === null => null,
            $field === 'department_id' => Department::whereKey($value)->value('name'),
            $field === 'designation_id' => Designation::whereKey($value)->value('title'),
            $field === 'manager_id' => Employee::withTrashed()->find($value)?->full_name,
            $value instanceof DateTimeInterface => $value->format('Y-m-d'),
            $value instanceof BackedEnum => $value->label(),
            default => (string) $value,
        };
    }

    private function recordHistory(
        Employee $employee,
        string $type,
        array $changes,
        string $effectiveOn,
        ?string $reason,
        User $actor,
    ): void {
        $employee->histories()->create([
            'change_type' => $type,
            'changes' => $changes,
            'effective_on' => $effectiveOn,
            'reason' => $reason,
            'changed_by' => $actor->id,
        ]);
    }
}
