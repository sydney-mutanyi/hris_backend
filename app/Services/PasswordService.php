<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;

class PasswordService
{
    /** Brokers whose tokens may be used to set a password. */
    private const BROKERS = ['users', 'invitations'];

    public function __construct(
        private readonly SessionRevoker $sessions,
        private readonly AuditLogger $audit,
    ) {}

    /** Silent when the address is unknown or deactivated, so accounts cannot be discovered. */
    public function sendResetLink(string $email): void
    {
        Password::broker('users')->sendResetLink(['email' => $email, 'is_active' => true]);
    }

    public function reset(array $data): void
    {
        $credentials = [...$data, 'is_active' => true];

        foreach (self::BROKERS as $broker) {
            $status = Password::broker($broker)->reset($credentials, function (User $user, string $password) {
                DB::transaction(function () use ($user, $password) {
                    $user->forceFill(['password' => $password, 'password_set_at' => now(), 'temporary_password_expires_at' => null])->save();
                    $this->sessions->revoke($user);
                    $this->audit->record('auth.password_reset', $user, actor: $user);
                });

                // A used link of either kind invalidates the other.
                foreach (self::BROKERS as $name) {
                    Password::broker($name)->deleteToken($user);
                }
            });

            if ($status === Password::PASSWORD_RESET) {
                return;
            }
        }

        // One message for a wrong address, wrong token or expired token.
        throw ValidationException::withMessages([
            'email' => ['This password link is invalid or has expired. Request a new one.'],
        ]);
    }

    public function change(User $user, string $password, ?string $currentSessionId): void
    {
        DB::transaction(function () use ($user, $password, $currentSessionId) {
            $user->forceFill(['password' => $password, 'password_set_at' => now(), 'temporary_password_expires_at' => null])->save();
            $this->sessions->revoke($user, $currentSessionId);

            // No earlier link may replace the password just chosen.
            foreach (self::BROKERS as $broker) {
                Password::broker($broker)->deleteToken($user);
            }

            $this->audit->record('auth.password_changed', $user, actor: $user);
        });
    }
}
