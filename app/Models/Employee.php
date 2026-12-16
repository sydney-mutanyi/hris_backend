<?php

namespace App\Models;

use App\Enums\EmploymentStatus;
use App\Enums\EmploymentType;
use App\Enums\PermissionName;
use App\Enums\ProbationStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

// user_id and employment_status change only through their own services.
#[Fillable([
    'employee_number', 'first_name', 'middle_name', 'last_name',
    'date_of_birth', 'gender', 'nationality', 'personal_email', 'personal_phone', 'residential_address',
    'national_id_number', 'kra_pin', 'employment_type', 'department_id', 'designation_id', 'manager_id', 'joined_on',
    'contract_start_on', 'contract_end_on', 'probation_status', 'probation_end_on', 'work_location',
])]
class Employee extends Model
{
    use HasFactory, SoftDeletes;

    /** Fields visible only to the employee and holders of employees.view-sensitive. */
    public const PERSONAL_FIELDS = [
        'date_of_birth', 'gender', 'nationality', 'personal_email', 'personal_phone', 'residential_address',
        'national_id_number', 'kra_pin',
    ];

    /** A temporary password issued during this request, to be shown once. Never stored. */
    public ?array $issuedCredentials = null;

    protected $attributes = [
        'employment_status' => 'active', 'probation_status' => 'not_applicable',
        'user_id' => null, 'middle_name' => null, 'manager_id' => null, 'deleted_at' => null,
        'date_of_birth' => null, 'gender' => null, 'nationality' => null, 'personal_email' => null,
        'personal_phone' => null, 'residential_address' => null, 'contract_start_on' => null,
        'contract_end_on' => null, 'probation_end_on' => null, 'work_location' => null,
        'national_id_number' => null, 'kra_pin' => null,
    ];

    protected function casts(): array
    {
        return [
            'employment_status' => EmploymentStatus::class,
            'employment_type' => EmploymentType::class,
            'probation_status' => ProbationStatus::class,
            'date_of_birth' => 'date:Y-m-d',
            // Identity numbers are unreadable in a copy of the database.
            'national_id_number' => 'encrypted',
            'kra_pin' => 'encrypted',
            'joined_on' => 'date:Y-m-d',
            'contract_start_on' => 'date:Y-m-d',
            'contract_end_on' => 'date:Y-m-d',
            'probation_end_on' => 'date:Y-m-d',
        ];
    }

    public function getFullNameAttribute(): string
    {
        return implode(' ', array_filter([$this->first_name, $this->middle_name, $this->last_name]));
    }

    /**
     * The only definition of which records a user may see. Lists, single
     * records and lookups all go through it.
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        if (! $user->can(PermissionName::EmployeesManage->value)) {
            $query->whereNull($query->qualifyColumn('deleted_at'));
        }

        if ($user->can(PermissionName::EmployeesViewAll->value)) {
            return;
        }

        $own = $user->employee;

        $query->where(function (Builder $query) use ($user, $own) {
            // Everyone may see their own record.
            $query->where($query->qualifyColumn('user_id'), $user->id);

            if ($own === null || ! $own->employment_status->isCurrent()) {
                return;
            }

            if ($user->can(PermissionName::EmployeesViewDepartment->value)) {
                $headed = Department::where('head_employee_id', $own->id)->pluck('id')->all();

                if ($headed !== []) {
                    $query->orWhereIn($query->qualifyColumn('department_id'), Department::withDescendants($headed));
                }
            }

            if ($user->can(PermissionName::EmployeesViewTeam->value)) {
                $query->orWhere($query->qualifyColumn('manager_id'), $own->id);
            }
        });
    }

    /** Whose leave this user may look at. */
    public function scopeLeaveVisibleTo(Builder $query, User $user): void
    {
        if (LeaveApplication::seesEverything($user)) {
            return;
        }

        $own = $user->employee;

        $query->where(function (Builder $query) use ($user, $own) {
            $query->where($query->qualifyColumn('user_id'), $user->id);

            if ($own === null || ! $own->employment_status->isCurrent()
                || ! $user->can(PermissionName::LeaveApproveAssigned->value)) {
                return;
            }

            $query->orWhere($query->qualifyColumn('manager_id'), $own->id);
            $headed = Department::where('head_employee_id', $own->id)->pluck('id')->all();

            if ($headed !== []) {
                $query->orWhereIn($query->qualifyColumn('department_id'), Department::withDescendants($headed));
            }
        });
    }

    public function isOwnedBy(User $user): bool
    {
        return $this->user_id !== null && $this->user_id === $user->id;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function designation(): BelongsTo
    {
        return $this->belongsTo(Designation::class);
    }

    public function manager(): BelongsTo
    {
        return $this->belongsTo(self::class, 'manager_id')->withTrashed();
    }

    public function directReports(): HasMany
    {
        return $this->hasMany(self::class, 'manager_id');
    }

    public function leaveApplications(): HasMany
    {
        return $this->hasMany(LeaveApplication::class);
    }

    public function histories(): HasMany
    {
        return $this->hasMany(EmploymentHistory::class);
    }

    public function emergencyContacts(): HasMany
    {
        return $this->hasMany(EmergencyContact::class)->orderBy('priority')->orderBy('id');
    }

    public function nextOfKin(): HasMany
    {
        return $this->hasMany(EmployeeContact::class)->where('type', 'next_of_kin')->orderBy('id');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(EmployeeDocument::class);
    }

    /**
     * Staff are named in page addresses by employee number. "/" cannot sit in
     * an address, so it is written "~"; a number of digits only is marked with
     * a leading "~" so it is never taken for a record id.
     */
    public function reference(): string
    {
        $address = str_replace('/', '~', $this->employee_number);

        return ctype_digit($address) ? "~{$address}" : $address;
    }

    /** By reference, or by plain record id for requests and older links. */
    public function scopeWhereReference(Builder $query, string $value): void
    {
        if (ctype_digit($value)) {
            $query->whereKey((int) $value);

            return;
        }

        $number = preg_match('/^~(\d+)$/', $value, $parts) ? $parts[1] : str_replace('~', '/', $value);
        $query->where('employee_number', $number);
    }

    public static function referenceFor(?int $id): ?string
    {
        return $id ? static::withTrashed()->find($id)?->reference() : null;
    }
}
