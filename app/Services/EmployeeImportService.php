<?php

namespace App\Services;

use App\Enums\EmploymentType;
use App\Enums\PermissionName;
use App\Enums\ProbationStatus;
use App\Http\Requests\Employees\SaveEmployeeRequest;
use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\User;
use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Creates many employee records from a CSV file. All or nothing: the file is
 * imported only when every row is valid. A preview runs the same checks and
 * keeps nothing. Sign-in accounts are not created here; HR creates them
 * afterwards with the existing "employees without an account" batch.
 */
class EmployeeImportService
{
    public const MAX_ROWS = 1000;

    private const MAX_ERRORS = 200;

    /** CSV column => employee field. Order is the template's order. */
    public const COLUMNS = [
        'employee_number' => 'employee_number',
        'first_name' => 'first_name',
        'middle_name' => 'middle_name',
        'last_name' => 'last_name',
        'department' => 'department_id',
        'designation' => 'designation_id',
        'manager_employee_number' => 'manager_id',
        'employment_type' => 'employment_type',
        'joined_on' => 'joined_on',
        'probation_status' => 'probation_status',
        'probation_end_on' => 'probation_end_on',
        'contract_start_on' => 'contract_start_on',
        'contract_end_on' => 'contract_end_on',
        'work_location' => 'work_location',
        'date_of_birth' => 'date_of_birth',
        'gender' => 'gender',
        'nationality' => 'nationality',
        'personal_email' => 'personal_email',
        'personal_phone' => 'personal_phone',
        'residential_address' => 'residential_address',
        'national_id_number' => 'national_id_number',
        'kra_pin' => 'kra_pin',
    ];

    private const REQUIRED = [
        'first_name', 'last_name', 'department', 'designation', 'employment_type', 'joined_on', 'probation_status',
    ];

    public function __construct(
        private readonly EmployeeService $employees,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return array{imported: bool, rows: int, errors: list<array{row: int, column: ?string, message: string}>, created: list<array{row: int, id: int, employee_number: string, full_name: string}>}
     */
    public function import(User $actor, string $path, bool $commit): array
    {
        [$rows, $fileErrors] = $this->read($path);

        if ($fileErrors !== []) {
            return $this->result(false, count($rows), $fileErrors, []);
        }

        if (! $actor->can(PermissionName::EmployeesViewSensitive->value)) {
            $personal = array_keys(array_intersect(self::COLUMNS, Employee::PERSONAL_FIELDS));

            foreach ($rows as $line => $row) {
                foreach ($personal as $column) {
                    if (($row[$column] ?? null) !== null) {
                        return $this->result(false, count($rows), [[
                            'row' => $line, 'column' => $column,
                            'message' => 'You are not allowed to import personal details. Leave the personal columns empty.',
                        ]], []);
                    }
                }
            }
        }

        $errors = [];
        $created = [];

        DB::beginTransaction();

        try {
            foreach ($rows as $line => $row) {
                $rowErrors = [];
                $data = $this->map($row, $rowErrors);

                if ($rowErrors === []) {
                    $validator = Validator::make($data, SaveEmployeeRequest::recordRules());

                    if ($validator->fails()) {
                        $rowErrors = $validator->errors()->toArray();
                    }
                }

                if ($rowErrors === []) {
                    try {
                        $employee = $this->employees->create($actor, $validator->validated(), withAccount: false);
                        $created[] = [
                            'row' => $line,
                            'id' => $employee->id,
                            'employee_number' => $employee->employee_number,
                            'full_name' => $employee->full_name,
                        ];
                    } catch (ValidationException $e) {
                        $rowErrors = $e->errors();
                    }
                }

                foreach ($rowErrors as $field => $messages) {
                    foreach ((array) $messages as $message) {
                        $errors[] = ['row' => $line, 'column' => $this->column($field), 'message' => $message];
                    }
                }
            }

            if (! $commit || $errors !== []) {
                DB::rollBack();

                return $this->result(false, count($rows), $errors, $commit ? [] : $created);
            }

            $this->audit->record('employee.imported', null, new: ['count' => count($created)]);
            DB::commit();
        } catch (Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        return $this->result(true, count($rows), [], $created);
    }

    /** A CSV header line with every column, for HR to fill in. */
    public function template(): string
    {
        return implode(',', array_keys(self::COLUMNS))."\r\n";
    }

    /**
     * Rows keyed by their line number in the file, values trimmed, blanks as null.
     *
     * @return array{0: array<int, array<string, ?string>>, 1: list<array{row: int, column: ?string, message: string}>}
     */
    private function read(string $path): array
    {
        $handle = fopen($path, 'r');

        if ($handle === false) {
            return [[], [$this->fileError('The file could not be read.')]];
        }

        try {
            $header = fgetcsv($handle, escape: '');

            if (! is_array($header) || $header === [null]) {
                return [[], [$this->fileError('The file is empty. Start from the template.')]];
            }

            $header = array_map(function (?string $name) {
                $name = preg_replace('/^\xEF\xBB\xBF/', '', (string) $name);

                return str_replace([' ', '-'], '_', mb_strtolower(trim($name)));
            }, $header);

            $errors = [];
            $unknown = array_diff(array_filter($header, fn ($h) => $h !== ''), array_keys(self::COLUMNS));
            $missing = array_diff(self::REQUIRED, $header);
            $repeated = array_unique(array_diff_assoc($header, array_unique($header)));

            if ($unknown !== []) {
                $errors[] = $this->fileError('Unknown column(s): '.implode(', ', $unknown).'. Use the template\'s column names.');
            }

            if ($missing !== []) {
                $errors[] = $this->fileError('Missing column(s): '.implode(', ', $missing).'.');
            }

            if ($repeated !== []) {
                $errors[] = $this->fileError('Repeated column(s): '.implode(', ', $repeated).'.');
            }

            if ($errors !== []) {
                return [[], $errors];
            }

            $rows = [];
            $line = 1;

            while (($values = fgetcsv($handle, escape: '')) !== false) {
                $line++;
                $values = array_map(fn ($v) => ($v = trim((string) $v)) === '' ? null : $v, $values);

                if (array_filter($values, fn ($v) => $v !== null) === []) {
                    continue;
                }

                if (count($values) > count($header)) {
                    $errors[] = ['row' => $line, 'column' => null, 'message' => 'This row has more values than there are columns.'];

                    continue;
                }

                if (count($rows) >= self::MAX_ROWS) {
                    return [$rows, [$this->fileError('The file has more than '.self::MAX_ROWS.' employees. Split it into smaller files.')]];
                }

                $rows[$line] = array_combine($header, array_pad($values, count($header), null));
            }

            if ($rows === [] && $errors === []) {
                $errors[] = $this->fileError('The file has no employees below the column names.');
            }

            return [$rows, $errors];
        } finally {
            fclose($handle);
        }
    }

    /**
     * Turns names and labels into the values the employee form sends.
     *
     * @param  array<string, ?string>  $row
     * @param  array<string, list<string>>  $errors
     */
    private function map(array $row, array &$errors): array
    {
        $data = [];

        foreach (self::COLUMNS as $column => $field) {
            $data[$field] = $row[$column] ?? null;
        }

        foreach (['national_id_number', 'kra_pin'] as $field) {
            if ($data[$field] !== null) {
                $data[$field] = mb_strtoupper($data[$field]);
            }
        }

        if ($data['kra_pin'] !== null) {
            $data['kra_pin'] = preg_replace('/[\s.\-]+/', '', $data['kra_pin']);
        }

        $data['employment_type'] = $this->enum(EmploymentType::class, $data['employment_type']);
        $data['probation_status'] = $this->enum(ProbationStatus::class, $data['probation_status']);

        if ($row['department'] ?? null) {
            $data['department_id'] = Department::where('name', $row['department'])->value('id');

            if ($data['department_id'] === null) {
                $errors['department_id'][] = "No department is called \"{$row['department']}\".";
            }
        }

        if ($row['designation'] ?? null) {
            // A title can exist in several departments: prefer this row's, then a shared one.
            $data['designation_id'] = Designation::where('title', $row['designation'])
                ->orderByRaw('CASE WHEN department_id = ? THEN 0 WHEN department_id IS NULL THEN 1 ELSE 2 END', [$data['department_id'] ?? 0])
                ->value('id');

            if ($data['designation_id'] === null) {
                $errors['designation_id'][] = "No designation is called \"{$row['designation']}\".";
            }
        }

        if ($row['manager_employee_number'] ?? null) {
            // Earlier rows of the same file are already saved inside the transaction.
            $data['manager_id'] = Employee::where('employee_number', $row['manager_employee_number'])->value('id');

            if ($data['manager_id'] === null) {
                $errors['manager_id'][] = "No employee has the number \"{$row['manager_employee_number']}\". "
                    .'A manager in the same file must appear on an earlier row.';
            }
        }

        return array_filter($data, fn ($v) => $v !== null);
    }

    /** Accepts the stored value ("part_time") or its label ("Part time"). */
    private function enum(string $class, ?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $wanted = str_replace([' ', '-'], '_', mb_strtolower($value));

        /** @var BackedEnum $case */
        foreach ($class::cases() as $case) {
            if ($wanted === $case->value || $wanted === str_replace(' ', '_', mb_strtolower($case->label()))) {
                return $case->value;
            }
        }

        // Left as typed, so validation reports it.
        return $value;
    }

    private function column(string $field): string
    {
        return array_search($field, self::COLUMNS, true) ?: $field;
    }

    private function fileError(string $message): array
    {
        return ['row' => 0, 'column' => null, 'message' => $message];
    }

    private function result(bool $imported, int $rows, array $errors, array $created): array
    {
        return [
            'imported' => $imported,
            'rows' => $rows,
            'error_count' => count($errors),
            'errors' => array_slice($errors, 0, self::MAX_ERRORS),
            'created' => $created,
        ];
    }
}
