<?php

namespace App\Http\Requests\Employees;

use App\Enums\EmploymentType;
use App\Enums\PermissionName;
use App\Enums\ProbationStatus;
use App\Models\Employee;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Used for both creation and update. */
class SaveEmployeeRequest extends FormRequest
{
    public function authorize(): bool
    {
        $employee = $this->route('employee');

        $allowed = $employee
            ? $this->user()->can('update', $employee)
            : $this->user()->can('create', Employee::class);

        // Sending personal data requires the right to see it.
        if ($allowed && $this->hasAny(Employee::PERSONAL_FIELDS)) {
            $allowed = $this->user()->can(PermissionName::EmployeesViewSensitive->value);
        }

        if ($allowed && $this->filled('account_email')) {
            $allowed = $this->user()->can(PermissionName::EmployeesCreateAccount->value);
        }

        return $allowed;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('account_email'))) {
            $this->merge(['account_email' => mb_strtolower(trim($this->input('account_email')))]);
        }

        foreach (['national_id_number', 'kra_pin'] as $field) {
            if (is_string($this->input($field))) {
                $this->merge([$field => mb_strtoupper(trim($this->input($field)))]);
            }
        }

        // A PIN typed with spaces, dashes or dots is the same PIN.
        if (is_string($this->input('kra_pin'))) {
            $this->merge(['kra_pin' => preg_replace('/[\s.\-]+/', '', $this->input('kra_pin'))]);
        }
    }

    public function rules(): array
    {
        $employee = $this->route('employee');

        return [
            ...self::recordRules($employee),
            // Update only: when the change takes effect, and why.
            'effective_on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'reason' => ['nullable', 'string', 'max:500'],
            // Creation only.
            'account_email' => $employee ? ['prohibited'] : ['nullable', 'email', 'max:255'],
            'account_access' => $employee ? ['prohibited'] : ['sometimes', 'nullable', Rule::in(['invitation', 'temporary'])],
            // Staff who administer the system are employees too: the new record can be their own.
            'link_own_account' => $employee ? ['prohibited'] : ['sometimes', 'boolean'],
            'start_onboarding' => $employee ? ['prohibited'] : ['sometimes', 'boolean'],
        ];
    }

    /** Rules for the employee columns themselves, shared with the import. */
    public static function recordRules(?Employee $employee = null): array
    {
        $date = ['nullable', 'date_format:Y-m-d'];

        return [
            'employee_number' => [
                $employee ? 'required' : 'nullable', 'string', 'max:30', 'regex:/^[A-Za-z0-9\-\/]+$/',
                Rule::unique('employees', 'employee_number')->ignore($employee),
            ],
            'first_name' => ['required', 'string', 'max:100'],
            'middle_name' => ['nullable', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'date_of_birth' => [...$date, 'before:today'],
            'gender' => ['nullable', 'string', 'max:30'],
            'nationality' => ['nullable', 'string', 'max:100'],
            'personal_email' => ['nullable', 'email', 'max:255'],
            'personal_phone' => ['nullable', 'string', 'max:30', 'regex:/^[0-9+()\-\s]+$/'],
            'residential_address' => ['nullable', 'string', 'max:1000'],
            // Passport numbers are accepted for people without a national ID.
            'national_id_number' => ['nullable', 'string', 'max:30', 'regex:/^[A-Z0-9\-\/ ]+$/'],
            // Usually a letter, nine digits, a letter; kept loose so an unusual PIN never blocks saving.
            'kra_pin' => ['nullable', 'string', 'max:20', 'regex:/^[A-Z0-9]+$/'],
            'employment_type' => ['required', Rule::enum(EmploymentType::class)],
            'department_id' => ['required', 'integer', Rule::exists('departments', 'id')],
            'designation_id' => ['required', 'integer', Rule::exists('designations', 'id')],
            'manager_id' => ['nullable', 'integer', Rule::exists('employees', 'id')->withoutTrashed()],
            'joined_on' => ['required', 'date_format:Y-m-d'],
            'contract_start_on' => [...$date, 'required_with:contract_end_on'],
            'contract_end_on' => $date,
            'probation_status' => ['required', Rule::enum(ProbationStatus::class)],
            'probation_end_on' => $date,
            'work_location' => ['nullable', 'string', 'max:150'],
        ];
    }

    /** @return array<string, mixed> only employee columns */
    public function employeeData(): array
    {
        return $this->safe()->except(['effective_on', 'reason', 'account_email', 'account_access', 'link_own_account', 'start_onboarding']);
    }
}
