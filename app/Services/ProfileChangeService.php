<?php

namespace App\Services;

use App\Enums\PermissionName;
use App\Models\Employee;
use App\Models\ProfileChangeRequest;
use App\Models\User;
use App\Notifications\AppNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Employees keep their own personal details current. A change waits for HR,
 * who sees what it replaces, and is applied only when HR agrees.
 */
class ProfileChangeService
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly Notifier $notifier,
        private readonly EmployeeService $employees,
    ) {}

    /**
     * @param  array{personal?: array<string, ?string>, emergency_contacts?: array, next_of_kin?: array, note?: ?string}  $data
     */
    public function submit(User $actor, Employee $employee, array $data): ProfileChangeRequest
    {
        return DB::transaction(function () use ($actor, $employee, $data) {
            $employee = Employee::lockForUpdate()->with('emergencyContacts', 'nextOfKin')->findOrFail($employee->id);

            if (! $employee->employment_status->isCurrent()) {
                $this->fail('changes', 'Only current employees can update their details.');
            }

            if (ProfileChangeRequest::where('employee_id', $employee->id)->where('status', 'pending')->exists()) {
                $this->fail('changes', 'A change is already waiting for HR. Withdraw it first to send a different one.');
            }

            $current = $this->snapshot($employee);
            $changes = [];
            $previous = [];

            foreach ($data['personal'] ?? [] as $field => $value) {
                $value = is_string($value) ? trim($value) : $value;
                $value = $value === '' ? null : $value;

                if (array_key_exists($field, ProfileChangeRequest::FIELDS) && $value !== $current['personal'][$field]) {
                    $changes['personal'][$field] = $value;
                    $previous['personal'][$field] = $current['personal'][$field];
                }
            }

            foreach (['emergency_contacts', 'next_of_kin'] as $list) {
                if (isset($data[$list]) && $this->normalise($list, $data[$list]) !== $current[$list]) {
                    $changes[$list] = $this->normalise($list, $data[$list]);
                    $previous[$list] = $current[$list];
                }
            }

            if ($changes === []) {
                $this->fail('changes', 'Nothing has changed from the details on record.');
            }

            $request = ProfileChangeRequest::create([
                'employee_id' => $employee->id, 'changes' => $changes, 'previous' => $previous,
                'note' => $data['note'] ?? null, 'requested_by' => $actor->id,
            ]);

            $this->audit->record('profile_change.requested', $request, new: ['fields' => array_keys($changes)]);
            $this->notifier->send($this->approvers($employee), new AppNotification(
                'profile', 'Personal details to review',
                "{$employee->full_name} has asked to update their personal details.",
                '/employees/'.$employee->reference().'?tab=personal',
            ));

            return $request;
        });
    }

    public function mayDecide(User $user, ProfileChangeRequest $request): bool
    {
        return $user->can('updateSensitive', $request->employee) && ! $request->employee->isOwnedBy($user);
    }

    public function approve(User $actor, ProfileChangeRequest $request, ?string $comment): ProfileChangeRequest
    {
        return DB::transaction(function () use ($actor, $request, $comment) {
            $request = $this->lockPending($request);
            $employee = $request->employee;
            $changes = $request->changes;

            if (isset($changes['personal'])) {
                $old = $employee->only(array_keys($changes['personal']));
                $employee->forceFill($changes['personal'])->save();
                $this->audit->record('employee.personal_updated', $employee, $old, $changes['personal']);
            }

            if (isset($changes['emergency_contacts']) || isset($changes['next_of_kin'])) {
                $this->employees->replaceContacts($employee, $changes['emergency_contacts'] ?? null, $changes['next_of_kin'] ?? null);
            }

            return $this->decide($actor, $request, 'approved', $comment, 'Your personal details have been updated.');
        });
    }

    public function reject(User $actor, ProfileChangeRequest $request, string $comment): ProfileChangeRequest
    {
        return DB::transaction(fn () => $this->decide(
            $actor, $this->lockPending($request), 'rejected', $comment, "HR did not apply your change: {$comment}",
        ));
    }

    public function withdraw(User $actor, ProfileChangeRequest $request): ProfileChangeRequest
    {
        return DB::transaction(function () use ($actor, $request) {
            $request = $this->lockPending($request);
            $request->forceFill(['status' => 'withdrawn', 'decided_by' => $actor->id, 'decided_at' => now()])->save();
            $this->audit->record('profile_change.withdrawn', $request);

            return $request;
        });
    }

    /** The details as they stand, in the shape a change is stored in. */
    public function snapshot(Employee $employee): array
    {
        return [
            'personal' => $employee->only(array_keys(ProfileChangeRequest::FIELDS)),
            'emergency_contacts' => $this->normalise('emergency_contacts', $employee->emergencyContacts->toArray()),
            'next_of_kin' => $this->normalise('next_of_kin', $employee->nextOfKin->toArray()),
        ];
    }

    private function decide(User $actor, ProfileChangeRequest $request, string $status, ?string $comment, string $message): ProfileChangeRequest
    {
        $request->forceFill([
            'status' => $status, 'decided_by' => $actor->id, 'decided_at' => now(), 'decision_comment' => $comment,
        ])->save();
        $this->audit->record("profile_change.{$status}", $request);
        $this->notifier->send([$request->employee->user], new AppNotification(
            'profile', $status === 'approved' ? 'Details updated' : 'Details change not applied', $message, '/my-record?tab=personal',
        ));

        return $request;
    }

    private function lockPending(ProfileChangeRequest $request): ProfileChangeRequest
    {
        $request = ProfileChangeRequest::lockForUpdate()->with('employee.user')->findOrFail($request->id);

        if ($request->status !== 'pending') {
            $this->fail('changes', 'This change has already been '.$request->status.'.');
        }

        return $request;
    }

    /** Keeps only the stored fields, in order, with blanks as null, so lists compare reliably. */
    private function normalise(string $list, array $rows): array
    {
        $fields = $list === 'emergency_contacts'
            ? ['name', 'relationship', 'phone']
            : ['full_name', 'relationship', 'phone', 'email', 'address'];

        return array_values(array_map(fn (array $row) => array_combine($fields, array_map(
            fn (string $f) => isset($row[$f]) && trim((string) $row[$f]) !== '' ? trim((string) $row[$f]) : null, $fields,
        )), $rows));
    }

    /** @return iterable<User> */
    private function approvers(Employee $employee): iterable
    {
        return User::permission(PermissionName::EmployeesViewSensitive->value)->get()
            ->filter(fn (User $u) => $u->can('updateSensitive', $employee) && ! $employee->isOwnedBy($u));
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => [$message]]);
    }
}
