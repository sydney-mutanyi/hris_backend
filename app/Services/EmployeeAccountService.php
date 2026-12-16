<?php

namespace App\Services;

use App\Enums\EmploymentStatus;
use App\Enums\RoleName;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** The sign-in account of an employee, as HR manages it. */
class EmployeeAccountService
{
    public function __construct(
        private readonly UserService $users,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Gives a record its account: links the one using this email, or creates
     * one with the Employee role only.
     *
     * A new account with an email is sent an invitation, unless a temporary
     * password is asked for. Without an email a temporary password is the only
     * way in. With $disclose false the actor may not hand out passwords, so
     * none is issued.
     *
     * @return array{created: bool, credentials: ?array<string, string>}
     */
    public function provision(
        User $actor,
        Employee $employee,
        ?string $email,
        bool $temporary = false,
        bool $disclose = true,
    ): array {
        return DB::transaction(function () use ($actor, $employee, $email, $temporary, $disclose) {
            $employee = Employee::lockForUpdate()->findOrFail($employee->id);

            if ($employee->user_id !== null) {
                $this->fail('This employee already has an account.');
            }

            $user = $email === null ? null : User::where('email', $email)->lockForUpdate()->first();
            $created = $user === null;
            $temporary = $disclose && ($temporary || $email === null);

            if ($created) {
                $user = $this->users->create(
                    $actor, $employee->full_name, $email, [RoleName::Employee->value], invite: ! $temporary,
                );
            } elseif ($user->is($actor) || ! $actor->canManage($user)) {
                $this->fail('You are not allowed to link this account.');
            } elseif (Employee::withTrashed()->where('user_id', $user->id)->exists()) {
                $this->fail('This account is already linked to another employee.');
            }

            $employee->forceFill(['user_id' => $user->id])->save();
            $this->audit->record('employee.account_linked', $employee, new: ['user_id' => $user->id]);

            return [
                'created' => $created,
                'credentials' => $created && $temporary
                    ? $this->users->issueTemporaryPassword($user, notify: false)
                    : null,
            ];
        });
    }

    public function detach(User $actor, Employee $employee): void
    {
        DB::transaction(function () use ($actor, $employee) {
            $employee = Employee::lockForUpdate()->findOrFail($employee->id);
            $user = $employee->user;

            if ($user === null) {
                return;
            }

            if (! $actor->canManage($user)) {
                $this->fail('You are not allowed to unlink this account.');
            }

            // Without the record there would be nothing left to sign in with.
            if ($user->email === null) {
                $this->fail('This account signs in with the employee number. Add an email address before unlinking, or deactivate it.');
            }

            $employee->forceFill(['user_id' => null])->save();
            $this->audit->record('employee.account_unlinked', $employee, old: ['user_id' => $user->id]);
        });
    }

    /** An account still waiting for its first password is invited at the new address. */
    public function changeEmail(User $actor, Employee $employee, string $email): void
    {
        DB::transaction(function () use ($actor, $employee, $email) {
            $user = $this->account($employee);
            $this->ensureMayManage($actor, $user);

            if ($user->email === $email) {
                return;
            }

            if (User::where('email', $email)->whereKeyNot($user->id)->exists()) {
                $this->fail('Another account already uses this address.');
            }

            $this->users->update($user, ['email' => $email]);

            if ($user->is_active && $user->password_set_at === null && ! $user->mustChangePassword()) {
                $this->users->invite($user);
            }
        });
    }

    public function setActive(User $actor, Employee $employee, bool $active): void
    {
        $user = $this->account($employee);
        $this->ensureMayManage($actor, $user);
        $this->users->setActive($user, $active);
    }

    /** Emails the person a link. It reaches only their own inbox, so any account manager may ask. */
    public function sendPasswordLink(Employee $employee): void
    {
        $this->users->sendPasswordLink($this->account($employee));
    }

    /** @return array<string, string> shown once to the person who asked */
    public function issueTemporaryPassword(User $actor, Employee $employee): array
    {
        $user = $this->account($employee);
        $this->ensureMayManage($actor, $user);

        return $this->users->issueTemporaryPassword($user);
    }

    /**
     * Creates accounts for several records at once. One failure does not stop
     * the others.
     *
     * @param  list<array{employee_id: int, email?: ?string}>  $entries
     * @return array{created: int, credentials: list<array<string, string>>, failed: list<array{employee_id: int, name: ?string, reason: string}>}
     */
    public function createMissing(User $actor, array $entries): array
    {
        $result = ['created' => 0, 'credentials' => [], 'failed' => []];

        foreach ($entries as $entry) {
            $employee = Employee::visibleTo($actor)->find($entry['employee_id']);

            try {
                if ($employee === null || ! $actor->can('manageAccount', $employee)
                    || ! $employee->employment_status->isCurrent()) {
                    $this->fail('An account cannot be created for this record.');
                }

                $outcome = $this->provision($actor, $employee, $entry['email'] ?? null);
                $result['created']++;

                if ($outcome['credentials']) {
                    $result['credentials'][] = $outcome['credentials'];
                }
            } catch (ValidationException $e) {
                $result['failed'][] = [
                    'employee_id' => $entry['employee_id'],
                    'name' => $employee?->full_name,
                    'reason' => collect($e->errors())->flatten()->first(),
                ];
            }
        }

        return $result;
    }

    /** Current employees who cannot sign in because they have no account. */
    public function missing(User $actor): Builder
    {
        return Employee::query()
            ->visibleTo($actor)
            ->whereNull('user_id')
            ->whereIn('employment_status', EmploymentStatus::currentValues())
            ->orderBy('last_name')->orderBy('first_name')->orderBy('id');
    }

    private function account(Employee $employee): User
    {
        return $employee->user
            ?? throw ValidationException::withMessages(['user' => ['This employee has no account.']]);
    }

    private function ensureMayManage(User $actor, User $user): void
    {
        if ($user->is($actor) || ! $actor->canManage($user)) {
            $this->fail('This account holds authority you do not. Ask a system administrator.');
        }
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['account_email' => [$message]]);
    }
}
