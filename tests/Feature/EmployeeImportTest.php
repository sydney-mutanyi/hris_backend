<?php

namespace Tests\Feature;

use App\Enums\PermissionName;
use App\Enums\RoleName;
use App\Models\AuditLog;
use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class EmployeeImportTest extends TestCase
{
    private const HEADER = 'employee_number,first_name,last_name,department,designation,manager_employee_number,employment_type,joined_on,probation_status,personal_phone';

    protected function setUp(): void
    {
        parent::setUp();
        $finance = Department::factory()->create(['name' => 'Finance']);
        Designation::factory()->create(['title' => 'Accountant', 'department_id' => $finance->id]);
        Designation::factory()->create(['title' => 'Driver', 'department_id' => null]);
    }

    private function upload(string $csv, bool $commit, ?User $as = null): TestResponse
    {
        $this->actingAs($as ?? $this->userWithRole(RoleName::HrAdministrator));
        $file = UploadedFile::fake()->createWithContent('staff.csv', $csv);

        return $this->post('/api/v1/employee-imports', ['file' => $file, 'commit' => $commit ? '1' : '0'], ['Accept' => 'application/json']);
    }

    private function csv(string ...$rows): string
    {
        return implode("\n", [self::HEADER, ...$rows])."\n";
    }

    public function test_preview_keeps_nothing_and_commit_imports_with_managers_from_earlier_rows(): void
    {
        Notification::fake();
        $csv = "\xEF\xBB\xBF".$this->csv(
            'FIN-001,Amina,Otieno,finance,Accountant,,Permanent,2024-02-01,Confirmed,+254 700 000001',
            ',Brian,Kamau,Finance,Driver,FIN-001,part time,2025-03-10,on_probation,',
        );

        $this->upload($csv, false)->assertOk()
            ->assertJsonPath('data.imported', false)
            ->assertJsonPath('data.error_count', 0)
            ->assertJsonCount(2, 'data.created');
        $this->assertSame(0, Employee::count());

        $this->upload($csv, true)->assertOk()
            ->assertJsonPath('data.imported', true)
            ->assertJsonPath('data.created.1.employee_number', 'EMP-0001');

        $amina = Employee::where('employee_number', 'FIN-001')->firstOrFail();
        $brian = Employee::where('employee_number', 'EMP-0001')->firstOrFail();
        $this->assertSame($amina->id, $brian->manager_id);
        $this->assertSame('part_time', $brian->employment_type->value);
        $this->assertSame('+254 700 000001', $amina->personal_phone);
        $this->assertNull($amina->user_id, 'accounts are created afterwards');
        $this->assertSame('hired', $brian->histories()->value('change_type'));
        $this->assertTrue(AuditLog::where('action', 'employee.imported')->exists());
        Notification::assertNothingSent();
    }

    public function test_one_bad_row_stops_the_whole_file_and_errors_name_row_and_column(): void
    {
        $response = $this->upload($this->csv(
            'A-1,Amina,Otieno,Finance,Accountant,,permanent,2024-02-01,confirmed,',
            'A-1,Brian,Kamau,Nowhere,Accountant,X-9,salaried,01/02/2024,confirmed,',
        ), true)->assertOk()->assertJsonPath('data.imported', false);

        $errors = collect($response->json('data.errors'));
        $this->assertSame(0, Employee::count());
        $this->assertTrue($errors->every(fn ($e) => $e['row'] === 3));
        $this->assertEqualsCanonicalizing(
            ['department', 'manager_employee_number'],
            $errors->pluck('column')->unique()->values()->all(),
        );

        // Once names resolve, field rules and duplicates within the file are reported.
        $columns = collect($this->upload($this->csv(
            'A-1,Amina,Otieno,Finance,Accountant,,permanent,2024-02-01,confirmed,',
            'A-1,Brian,Kamau,Finance,Accountant,,salaried,01/02/2024,confirmed,',
        ), true)->json('data.errors'))->pluck('column')->all();
        $this->assertEqualsCanonicalizing(['employee_number', 'employment_type', 'joined_on'], $columns);
    }

    public function test_rules_of_the_employee_form_still_apply(): void
    {
        Department::factory()->create(['name' => 'Closed', 'is_active' => false]);

        $errors = $this->upload($this->csv(
            ',Amina,Otieno,Closed,Driver,,permanent,2024-02-01,confirmed,',
        ), false)->json('data.errors');

        $this->assertSame('department', $errors[0]['column']);
        $this->assertSame('Choose an active department.', $errors[0]['message']);
    }

    public function test_file_problems_are_reported_before_rows(): void
    {
        $this->upload("first_name,surname\nAmina,Otieno\n", false)->assertOk()
            ->assertJsonPath('data.errors.0.row', 0)
            ->assertJsonPath('data.errors.0.message', 'Unknown column(s): surname. Use the template\'s column names.');

        $this->upload(self::HEADER."\n", false)
            ->assertJsonPath('data.errors.0.message', 'The file has no employees below the column names.');
    }

    public function test_permissions(): void
    {
        $this->upload($this->csv(), false, $this->userWithRole(RoleName::Employee))->assertForbidden();

        // Allowed to create records but not to see personal details.
        $clerk = $this->userWithRole(RoleName::Employee);
        $clerk->givePermissionTo(PermissionName::EmployeesManage->value);

        $this->upload($this->csv(',Amina,Otieno,Finance,Driver,,permanent,2024-02-01,confirmed,+254 700 000001'), true, $clerk)
            ->assertJsonPath('data.imported', false)
            ->assertJsonPath('data.errors.0.column', 'personal_phone');

        $this->upload($this->csv(',Amina,Otieno,Finance,Driver,,permanent,2024-02-01,confirmed,'), true, $clerk)
            ->assertJsonPath('data.imported', true);
    }

    public function test_template_lists_every_column(): void
    {
        $this->actingAs($this->userWithRole(RoleName::HrAdministrator));

        $body = $this->get('/api/v1/employee-imports/template')->assertOk()->getContent();
        $this->assertStringStartsWith('employee_number,first_name,middle_name,last_name,department,', $body);
    }
}
