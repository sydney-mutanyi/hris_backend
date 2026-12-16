<?php

namespace App\Services;

use App\Enums\RoleName;
use App\Models\Role;
use App\Models\User;
use App\Notifications\InvitationNotification;
use App\Notifications\PasswordReplacedNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class UserService
{
    public function __construct(
        private readonly SessionRevoker $sessions,
        private readonly AuditLogger $audit,
    ) {}

    /** @param list<string> $roles */
    public function create(User $actor, string $name, ?string $email, array $roles, bool $invite = true): User
    {
        $this->ensureMayGrant($actor, $roles);

        $user = DB::transaction(function () use ($name, $email, $roles) {
            // Random and never disclosed: the person sets their own through the invitation.
            $user = User::create(['name' => $name, 'email' => $email, 'password' => Str::password(40)]);
            $user->syncRoles($roles);

            $this->audit->record('user.created', $user, new: [
                'name' => $name, 'email' => $email, 'roles' => $roles,
            ]);

            return $user;
        });

        if ($invite && $email !== null) {
            $this->invite($user);
        }

        return $user;
    }

    /** Queues the email. Queued does not mean delivered. */
    public function invite(User $user): void
    {
        if (! $user->is_active || $user->password_set_at !== null) {
            throw ValidationException::withMessages([
                'user' => ['Invitations can only be sent to active accounts that have not set a password.'],
            ]);
        }

        $this->ensureHasEmail($user);

        $token = Password::broker('invitations')->createToken($user);
        $user->notify(new InvitationNotification($token));
        $this->audit->record('user.invitation_queued', $user);
    }

    /** An invitation before the first password, a reset link after it. */
    public function sendPasswordLink(User $user): void
    {
        if ($user->password_set_at === null) {
            $this->invite($user);

            return;
        }

        $this->ensureActive($user);
        $this->ensureHasEmail($user);

        // Not the broker's own sender: staff asking again must not be silently throttled.
        $user->sendPasswordResetNotification(Password::broker('users')->createToken($user));
        $this->audit->record('user.password_reset_link_queued', $user);
    }

    /**
     * Replaces the password with a generated one that works until the person
     * chooses their own. Returned once and never stored readably.
     *
     * @return array{name: string, sign_in: string, temporary_password: string, expires_at: string}
     */
    public function issueTemporaryPassword(User $user, bool $notify = true): array
    {
        $this->ensureActive($user);

        $signIn = $user->signInName() ?? throw ValidationException::withMessages([
            'user' => ['Add an email address or link an employee record first: there is nothing to sign in with.'],
        ]);
        $password = $this->generatePassword();
        $expires = now()->addHours((int) config('hris.temporary_password_hours'));

        DB::transaction(function () use ($user, $password, $expires) {
            $user->forceFill(['password' => $password, 'temporary_password_expires_at' => $expires])->save();
            $this->sessions->revoke($user);
            // Links sent earlier stop working.
            Password::broker('users')->deleteToken($user);
            Password::broker('invitations')->deleteToken($user);
            $this->audit->record('user.temporary_password_issued', $user);
        });

        if ($notify && $user->email !== null) {
            $user->notify(new PasswordReplacedNotification);
        }

        return [
            'name' => $user->name,
            'sign_in' => $signIn,
            'temporary_password' => $password,
            'expires_at' => $expires->toIso8601String(),
        ];
    }

    public function update(User $user, array $data): User
    {
        return DB::transaction(function () use ($user, $data) {
            $old = $user->only(['name', 'email']);
            $user->fill($data);

            if (! $user->isDirty()) {
                return $user;
            }

            $emailChanged = $user->isDirty('email');

            if ($emailChanged) {
                // Links already sent to the previous address must stop working.
                DB::table('password_reset_tokens')->where('email', $old['email'])->delete();
                DB::table('invitation_tokens')->where('email', $old['email'])->delete();
            }

            $user->save();

            if ($emailChanged) {
                $this->sessions->revoke($user);
            }

            $this->audit->record('user.updated', $user, $old, $user->only(['name', 'email']));

            return $user;
        });
    }

    public function setActive(User $user, bool $active): User
    {
        return DB::transaction(function () use ($user, $active) {
            if (! $active) {
                $this->ensureNotLastSuperAdministrator($user);
            }

            if ($user->is_active === $active) {
                return $user;
            }

            $user->forceFill(['is_active' => $active])->save();

            if (! $active) {
                $this->sessions->revoke($user);
                Password::broker('users')->deleteToken($user);
                Password::broker('invitations')->deleteToken($user);
            }

            $this->audit->record(
                $active ? 'user.activated' : 'user.deactivated',
                $user,
                ['is_active' => ! $active],
                ['is_active' => $active],
            );

            return $user;
        });
    }

    /** @param list<string> $roles */
    public function syncRoles(User $actor, User $user, array $roles): User
    {
        return DB::transaction(function () use ($actor, $user, $roles) {
            $current = $user->roles()->pluck('name')->all();

            // Both adding and removing a role requires authority over it.
            $this->ensureMayGrant($actor, [...array_diff($roles, $current), ...array_diff($current, $roles)]);

            if (! in_array(RoleName::SuperAdministrator->value, $roles, true)) {
                $this->ensureNotLastSuperAdministrator($user);
            }

            $user->syncRoles($roles);
            $this->audit->record('user.roles_changed', $user, ['roles' => $current], ['roles' => $roles]);

            return $user->load('roles');
        });
    }

    private function ensureActive(User $user): void
    {
        if (! $user->is_active) {
            throw ValidationException::withMessages(['user' => ['Activate the account first.']]);
        }
    }

    private function ensureHasEmail(User $user): void
    {
        if ($user->email === null) {
            throw ValidationException::withMessages([
                'user' => ['This account has no email address. Issue a temporary password instead.'],
            ]);
        }
    }

    /** Easy to read aloud and type: no look-alike characters, grouped in fours. */
    private function generatePassword(): string
    {
        $sets = ['ABCDEFGHJKMNPQRSTUVWXYZ', 'abcdefghjkmnpqrstuvwxyz', '23456789'];
        $all = implode('', $sets);

        do {
            $plain = '';

            for ($i = 0; $i < 12; $i++) {
                $plain .= $all[random_int(0, strlen($all) - 1)];
            }
        } while (array_filter($sets, fn (string $set) => strpbrk($plain, $set) === false) !== []);

        return implode('-', str_split($plain, 4));
    }

    /** @param list<string> $roles */
    private function ensureMayGrant(User $actor, array $roles): void
    {
        if ($actor->isSuperAdministrator() || $roles === []) {
            return;
        }

        $held = $actor->getAllPermissions()->pluck('name');

        foreach (Role::with('permissions')->whereIn('name', $roles)->get() as $role) {
            $exceeds = $role->name === RoleName::SuperAdministrator->value
                || $role->permissions->pluck('name')->diff($held)->isNotEmpty();

            if ($exceeds) {
                throw ValidationException::withMessages([
                    'roles' => ["You are not allowed to assign or remove the {$role->name} role."],
                ]);
            }
        }
    }

    /** Must run inside a transaction: the row locks serialise concurrent changes. */
    private function ensureNotLastSuperAdministrator(User $user): void
    {
        $activeIds = User::role(RoleName::SuperAdministrator->value)
            ->where('is_active', true)
            ->lockForUpdate()
            ->pluck('id');

        if ($activeIds->contains($user->id) && $activeIds->count() === 1) {
            throw ValidationException::withMessages([
                'user' => ['At least one active Super Administrator is required.'],
            ]);
        }
    }
}
