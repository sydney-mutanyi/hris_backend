<?php

namespace App\Services\Contracts;

use App\Enums\EmploymentType;
use App\Models\Contract;
use DateTimeInterface;

/**
 * The only fields a template may use, where each value comes from, and how a
 * template becomes the wording of one contract.
 */
class MergeFields
{
    private const PLACEHOLDER = '/\{\{\s*([a-z_]+)\s*\}\}/';

    private const EMPLOYEE = 'the employee record';

    private const PERSONAL = "the employee's personal information";

    private const CONTRACT = 'the contract';

    private const EMPLOYER = 'Employer details under System settings';

    private const ENTERED = 'the wording form';

    /** name => [label, group, where it is filled in] */
    private const FIELDS = [
        'employee_name' => ['Full name', 'Employee', self::EMPLOYEE],
        'employee_number' => ['Employee number', 'Employee', self::EMPLOYEE],
        'national_id' => ['National ID or passport number', 'Employee', self::PERSONAL],
        'kra_pin' => ['KRA PIN', 'Employee', self::PERSONAL],
        'nationality' => ['Nationality', 'Employee', self::PERSONAL],
        'date_of_birth' => ['Date of birth', 'Employee', self::PERSONAL],
        'residential_address' => ['Residential address', 'Employee', self::PERSONAL],
        'designation' => ['Designation', 'Employee', self::EMPLOYEE],
        'department' => ['Department', 'Employee', self::EMPLOYEE],
        'supervisor' => ['Reporting manager', 'Employee', self::EMPLOYEE],
        'work_location' => ['Work location', 'Employee', self::EMPLOYEE],
        'joining_date' => ['Date of joining', 'Employee', self::EMPLOYEE],
        'probation_end_date' => ['Probation end date', 'Employee', self::EMPLOYEE],
        'contract_reference' => ['Contract reference', 'Contract', self::CONTRACT],
        'contract_type' => ['Contract type', 'Contract', self::CONTRACT],
        'start_date' => ['Start date', 'Contract', self::CONTRACT],
        'end_date' => ['End date', 'Contract', self::CONTRACT],
        'notice_period' => ['Notice period', 'Contract', self::CONTRACT],
        'issue_date' => ['Date of issue', 'Contract', self::CONTRACT],
        'salary' => ['Salary', 'Contract', self::ENTERED],
        'employer_name' => ['Employer legal name', 'Employer', self::EMPLOYER],
        'employer_postal_address' => ['Employer postal address', 'Employer', self::EMPLOYER],
        'employer_physical_address' => ['Employer physical address', 'Employer', self::EMPLOYER],
        'employer_registration_number' => ['Employer registration number', 'Employer', self::EMPLOYER],
        'signatory_name' => ['Signatory name', 'Employer', self::EMPLOYER],
        'signatory_title' => ['Signatory title', 'Employer', self::EMPLOYER],
    ];

    public function __construct(private readonly EmployerDetails $employer) {}

    /** @return list<array{name: string, label: string, group: string}> */
    public function catalogue(): array
    {
        $list = [];

        foreach (self::FIELDS as $name => [$label, $group]) {
            $list[] = ['name' => $name, 'label' => $label, 'group' => $group];
        }

        return $list;
    }

    /** What is wrong with the fields written into a template. @return list<string> */
    public function problems(string $body): array
    {
        $problems = [];

        foreach ($this->used($body) as $name) {
            if (! isset(self::FIELDS[$name])) {
                $problems[] = "There is no field called {{{$name}}}.";
            }
        }

        if (preg_match('/\{\{|\}\}/', preg_replace(self::PLACEHOLDER, '', $body))) {
            $problems[] = 'A field is not written correctly. Use the form {{employee_name}}.';
        }

        return $problems;
    }

    /** @return list<string> */
    public function used(string $body): array
    {
        preg_match_all(self::PLACEHOLDER, $body, $matches);

        return array_values(array_unique($matches[1]));
    }

    /**
     * The template filled in for this contract. A value that is not on record
     * is marked in the text and listed, so nothing is ever issued with a blank.
     *
     * @return array{content: string, missing: list<array{field: string, label: string, where: string}>}
     */
    public function render(string $body, Contract $contract, ?string $salary, ?string $additionalTerms, DateTimeInterface $issuedOn): array
    {
        $values = $this->values($contract, $salary, $issuedOn);
        $missing = [];

        // One pass: text found in a value is never read as another field.
        $content = preg_replace_callback(self::PLACEHOLDER, function (array $match) use ($values, &$missing) {
            $name = $match[1];
            $value = trim((string) ($values[$name] ?? ''));

            if ($value === '') {
                [$label, , $where] = self::FIELDS[$name] ?? [$name, '', self::CONTRACT];

                if ($name === 'end_date') {
                    $where = 'the contract (it is open ended, so use wording without an end date)';
                }

                $missing[$name] = ['field' => $name, 'label' => $label, 'where' => $where];

                return "[Missing: {$label}]";
            }

            // A value stays on its line, so it cannot start a heading or a clause.
            return preg_replace('/\s*\R\s*/', ', ', $value);
        }, $body);

        if (filled($additionalTerms)) {
            $content = rtrim($content)."\n\n## Additional terms\n\n".trim($additionalTerms);
        }

        return ['content' => $content, 'missing' => array_values($missing)];
    }

    /** @return array<string, ?string> */
    private function values(Contract $contract, ?string $salary, DateTimeInterface $issuedOn): array
    {
        $contract->loadMissing('employee.department', 'employee.designation', 'employee.manager');
        $employee = $contract->employee;
        $employer = $this->employer->current();
        $date = fn (?DateTimeInterface $value) => $value?->format('j F Y');
        $notice = $contract->notice_period_days;

        return [
            'employee_name' => $employee->full_name,
            'employee_number' => $employee->employee_number,
            'national_id' => $employee->national_id_number,
            'kra_pin' => $employee->kra_pin,
            'nationality' => $employee->nationality,
            'date_of_birth' => $date($employee->date_of_birth),
            'residential_address' => $employee->residential_address,
            'designation' => $employee->designation->title,
            'department' => $employee->department->name,
            'supervisor' => $employee->manager?->full_name,
            'work_location' => $employee->work_location,
            'joining_date' => $date($employee->joined_on),
            'probation_end_date' => $date($employee->probation_end_on),
            'contract_reference' => $contract->reference(),
            'contract_type' => EmploymentType::from($contract->contract_type)->label(),
            'start_date' => $date($contract->start_date),
            'end_date' => $date($contract->end_date),
            'notice_period' => $notice === null ? null : $notice.($notice === 1 ? ' day' : ' days'),
            'issue_date' => $date($issuedOn),
            'salary' => $salary,
            'employer_name' => $employer['legal_name'],
            'employer_postal_address' => $employer['postal_address'],
            'employer_physical_address' => $employer['physical_address'],
            'employer_registration_number' => $employer['registration_number'],
            'signatory_name' => $employer['signatory_name'],
            'signatory_title' => $employer['signatory_title'],
        ];
    }
}
