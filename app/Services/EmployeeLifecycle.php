<?php

namespace App\Services;

use App\Enums\PermissionName;
use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\Onboarding;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Where a person stands between being recorded and being fully on board.
 * Nothing is stored: every step is read from the records that prove it.
 */
class EmployeeLifecycle
{
    /** Personal details a complete record holds. */
    private const PROFILE = [
        'date_of_birth' => 'date of birth',
        'personal_phone' => 'personal phone',
        'residential_address' => 'address',
    ];

    public function summary(User $viewer, Employee $employee): array
    {
        $own = $employee->isOwnedBy($viewer);
        $seesAccount = $own || $viewer->can('manageAccount', $employee);
        $seesChecklist = $own || $viewer->can(PermissionName::OnboardingView->value);

        $record = Onboarding::with('tasks')->where('employee_id', $employee->id)
            // One in progress or finished says more than a cancelled one.
            ->orderByRaw("status = 'cancelled'")->latest('id')->first();

        return [
            'steps' => $this->steps($viewer, $employee, $record),
            'account' => $seesAccount ? $this->account($viewer, $employee) : null,
            'onboarding_id' => $seesChecklist ? $record?->id : null,
            'abilities' => [
                'start' => $viewer->can(PermissionName::OnboardingManage->value)
                    && ! $employee->trashed()
                    && $employee->employment_status->isCurrent()
                    && $record?->status !== 'in_progress',
            ],
        ];
    }

    /** none, deactivated, temporary, temporary_expired, active, no_password, invited or expired. */
    public function accountState(?User $user): string
    {
        return match (true) {
            $user === null => 'none',
            ! $user->is_active => 'deactivated',
            $user->mustChangePassword() => $user->temporary_password_expires_at->isPast() ? 'temporary_expired' : 'temporary',
            $user->password_set_at !== null => 'active',
            $user->email === null => 'no_password',
            $this->openInvitation($user) => 'invited',
            default => 'expired',
        };
    }

    private function account(User $viewer, Employee $employee): array
    {
        $user = $employee->user;
        $state = $this->accountState($user);
        $manages = $viewer->can('manageAccount', $employee) && ($user === null || $viewer->canManage($user));

        return [
            'state' => $state,
            'email' => $user?->email,
            'sign_in' => $user ? ($user->email ?? $employee->employee_number) : null,
            'temporary_password_expires_at' => $user?->temporary_password_expires_at?->toIso8601String(),
            'roles' => $user ? $user->roles()->orderBy('name')->pluck('name') : [],
            'activated_at' => $user?->password_set_at?->toIso8601String(),
            'last_login_at' => $user?->last_login_at?->toIso8601String(),
            'invitations' => $user ? $this->invitations($user, $state) : [],
            'abilities' => [
                'manage' => $manages,
                'invite' => $manages && $user?->email !== null && in_array($state, ['invited', 'expired'], true),
                // A link goes only to the owner's inbox, so it needs no authority over the account.
                'email_link' => $viewer->can('manageAccount', $employee) && $user?->email !== null && $user->is_active,
                'temporary_password' => $manages && $user?->is_active === true,
            ],
        ];
    }

    /** Invitations sent to an account, newest first, as recorded in the audit log. */
    private function invitations(User $user, string $state): array
    {
        return AuditLog::with('user')
            ->where('action', 'user.invitation_queued')
            ->where('auditable_type', $user->getMorphClass())
            ->where('auditable_id', $user->id)
            ->latest('id')->limit(10)->get()
            ->values()
            ->map(fn (AuditLog $entry, int $index) => [
                'id' => $entry->id,
                'sent_at' => $entry->created_at->toIso8601String(),
                'sent_by' => $entry->user?->name,
                // Each new link stops the one before it from working.
                'status' => $index > 0 ? 'replaced' : match ($state) {
                    'active' => 'accepted',
                    'invited' => 'pending',
                    'deactivated', 'temporary', 'temporary_expired' => $user->password_set_at ? 'accepted' : 'cancelled',
                    default => 'expired',
                },
            ])->all();
    }

    private function openInvitation(User $user): bool
    {
        $minutes = (int) config('auth.passwords.invitations.expire');

        return DB::table(config('auth.passwords.invitations.table'))
            ->where('email', $user->email)
            ->where('created_at', '>', now()->subMinutes($minutes))
            ->exists();
    }

    /** @return list<string> what a complete record still lacks, in words */
    public function missingProfile(Employee $employee): array
    {
        $missing = array_values(array_filter(
            self::PROFILE,
            fn (string $field) => blank($employee->getAttribute($field)),
            ARRAY_FILTER_USE_KEY,
        ));

        if (! $employee->emergencyContacts()->exists()) {
            $missing[] = 'emergency contact';
        }

        return $missing;
    }

    /** @return list<array{key: string, label: string, done: bool, detail: ?string}> */
    private function steps(User $viewer, Employee $employee, ?Onboarding $record): array
    {
        $user = $employee->user;
        $active = $user?->password_set_at !== null;

        $missing = $this->missingProfile($employee);

        $documents = $employee->documents()->verified()->count();
        $handedIn = $employee->documents()->where('status', 'pending')->count();
        $live = $record && $record->status !== 'cancelled' ? $record : null;
        $awaited = $live?->tasks->where('type', 'document')->where('status', 'pending')->count() ?? 0;
        $open = $live?->tasks->where('status', 'pending')->count() ?? 0;
        $total = $live?->tasks->count() ?? 0;

        $steps = [
            $this->step('invited', 'Account issued', $user !== null,
                $user ? null : 'No sign-in account yet'),
            $this->step('account', 'Signed up', $active,
                $active || ! $user ? null : 'Waiting for the password to be set'),
            $this->step('profile', 'Profile', $missing === [],
                $missing !== [] && $viewer->can('viewSensitive', $employee)
                    ? 'Missing: '.implode(', ', $missing) : null),
            $this->step('documents', 'Documents', $documents > 0 && $awaited === 0 && $handedIn === 0,
                ! $viewer->can('viewDocuments', $employee) ? null : match (true) {
                    $handedIn > 0 => "{$handedIn} handed in, waiting for HR to check",
                    $awaited > 0 => "{$awaited} still to be collected",
                    $documents === 0 => 'Nothing on file',
                    default => "{$documents} on file",
                }),
            $this->step('checklist', 'Checklist', $live !== null && $open === 0,
                $live ? ($total - $open)." of {$total} tasks done" : 'Not started'),
        ];

        $complete = ! in_array(false, array_column($steps, 'done'), true);

        return [...$steps, $this->step('completed', 'Completed', $complete, null)];
    }

    private function step(string $key, string $label, bool $done, ?string $detail): array
    {
        return compact('key', 'label', 'done', 'detail');
    }
}
