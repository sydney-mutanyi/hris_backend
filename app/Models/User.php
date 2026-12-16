<?php

namespace App\Models;

use App\Enums\RoleName;
use App\Notifications\ResetPasswordNotification;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Spatie\Permission\Traits\HasRoles;

// is_active and the timestamps below are deliberately not mass assignable.
#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasRoles, Notifiable;

    protected string $guard_name = 'web';

    protected $attributes = [
        'is_active' => true,
        'password_set_at' => null,
        'temporary_password_expires_at' => null,
        'last_login_at' => null,
    ];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'is_active' => 'boolean',
            'password_set_at' => 'datetime',
            'temporary_password_expires_at' => 'datetime',
            'last_login_at' => 'datetime',
        ];
    }

    public function employee(): HasOne
    {
        return $this->hasOne(Employee::class);
    }

    /** True while using a password someone else issued. */
    public function mustChangePassword(): bool
    {
        return $this->temporary_password_expires_at !== null;
    }

    /** What the person types to sign in: their email, or else their employee number. */
    public function signInName(): ?string
    {
        return $this->email ?? $this->employee()->value('employee_number');
    }

    public function isSuperAdministrator(): bool
    {
        return $this->hasRole(RoleName::SuperAdministrator->value);
    }

    /**
     * Whether this user may administer the target: nobody may manage an
     * account holding more authority than their own.
     */
    public function canManage(User $target): bool
    {
        if ($this->isSuperAdministrator()) {
            return true;
        }

        return ! $target->isSuperAdministrator()
            && $target->getAllPermissions()->pluck('name')
                ->diff($this->getAllPermissions()->pluck('name'))
                ->isEmpty();
    }

    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new ResetPasswordNotification($token));
    }
}
