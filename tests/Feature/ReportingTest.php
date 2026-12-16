<?php

namespace Tests\Feature;

use App\Enums\RoleName;
use App\Models\Department;
use App\Models\Employee;
use App\Models\User;
use App\Support\Csv;
use Tests\TestCase;

class ReportingTest extends TestCase
{
    private User $hr;

    private User $headUser;

    private Employee $head;

    private Employee $member;

    private Employee $outsider;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-03-02 09:00:00');
        $this->hr = $this->userWithRole(RoleName::HrAdministrator);
        $department = Department::factory()->create(['name' => 'ICT']);
        $this->headUser = $this->userWithRole(RoleName::DepartmentHead);
        $this->head = Employee::factory()->create(['user_id' => $this->headUser->id, 'department_id' => $department->id]);
        $department->update(['head_employee_id' => $this->head->id]);
        $this->member = Employee::factory()->create(['department_id' => $department->id,
            'first_name' => '=HYPERLINK("x")', 'contract_end_on' => '2026-03-20', 'personal_phone' => '0700999']);
        $this->outsider = Employee::factory()->create(['employment_status' => 'resigned']);
    }

    public function test_hr_dashboard_counts_real_records(): void
    {
        $this->actingAs($this->hr)->getJson('/api/v1/dashboard')->assertOk()
            ->assertJsonPath('data.organisation.employees', ['total' => 3, 'active' => 2, 'inactive' => 1])
            ->assertJsonPath('data.organisation.by_department.0', ['label' => 'ICT', 'total' => 2])
            ->assertJsonPath('data.organisation.contracts_ending.0.id', $this->member->id)
            ->assertJsonPath('data.organisation.leave.pending', 0)
            ->assertJsonPath('data.organisation.recruitment.active_vacancies', 0)
            ->assertJsonPath('data.team', null);
    }

    public function test_the_dashboard_lists_work_anniversaries_coming_up(): void
    {
        // Naming someone in the list needs their employee number, which a partial read once left out.
        $colleague = Employee::factory()->create(['joined_on' => '2024-03-10']);

        $this->actingAs($this->hr)->getJson('/api/v1/dashboard')->assertOk()
            ->assertJsonPath('data.organisation.anniversaries.0.reference', $colleague->reference())
            ->assertJsonPath('data.organisation.anniversaries.0.years', 2)
            ->assertJsonPath('data.organisation.anniversaries.0.on', '2026-03-10');
    }

    public function test_dashboard_totals_are_not_limited_to_the_lists_shown(): void
    {
        Employee::factory()->count(12)->create(['contract_end_on' => '2026-02-01']);

        $this->actingAs($this->hr)->getJson('/api/v1/dashboard')->assertOk()
            ->assertJsonCount(10, 'data.organisation.contracts_overdue')
            ->assertJsonPath('data.organisation.contracts_overdue_total', 12)
            ->assertJsonPath('data.organisation.contracts_ending_total', 1);
    }

    public function test_each_role_sees_only_its_sections(): void
    {
        $this->actingAs($this->headUser)->getJson('/api/v1/dashboard')->assertOk()
            ->assertJsonPath('data.organisation', null)
            ->assertJsonPath('data.team.headcount', 1)
            ->assertJsonPath('data.team.members.0.id', $this->member->id)
            ->assertJsonPath('data.personal.employment.employee_number', $this->head->employee_number);

        $this->actingAs($this->userWithRole())->getJson('/api/v1/dashboard')->assertOk()
            ->assertJsonPath('data.organisation', null)->assertJsonPath('data.team', null)
            ->assertJsonPath('data.personal.employment', null)->assertJsonPath('data.accounts', null);

        // System administration does not open recruitment or HR requests.
        $this->actingAs($this->superAdmin())->getJson('/api/v1/dashboard')
            ->assertJsonMissingPath('data.organisation.recruitment')
            ->assertJsonMissingPath('data.organisation.open_requests');
    }

    public function test_reports_are_offered_and_scoped_by_permission(): void
    {
        $names = fn (User $u) => collect($this->actingAs($u)->getJson('/api/v1/reports')->json('data.reports'))
            ->pluck('name')->all();

        $this->assertSame([], $names($this->userWithRole()));
        $this->assertSame(['employees', 'leave-applications', 'leave-balances', 'contracts', 'performance'], $names($this->headUser));
        $this->assertSame(['employees', 'leave-applications', 'leave-balances', 'contracts', 'recruitment', 'onboarding', 'exits', 'profile-changes', 'hr-requests', 'performance', 'headcount', 'documents'], $names($this->hr));
        $this->assertContains('audit', $names($this->superAdmin()));

        $this->actingAs($this->headUser)->getJson('/api/v1/reports/employees')->assertOk()
            ->assertJsonPath('meta.total', 2)->assertJsonPath('columns.0.label', 'Employee number');
        $this->getJson('/api/v1/reports/recruitment')->assertForbidden();
        $this->getJson('/api/v1/reports/audit')->assertForbidden();
        $this->getJson('/api/v1/reports/nothing')->assertNotFound();
        $this->actingAs($this->hr)->getJson('/api/v1/reports/employees?status=resigned')->assertJsonPath('meta.total', 1);

        foreach (['leave-applications', 'leave-balances', 'recruitment', 'onboarding', 'hr-requests'] as $report) {
            $this->getJson("/api/v1/reports/{$report}?from=2026-01-01&to=2026-12-31")->assertOk();
        }
    }

    public function test_exports_match_the_screen_hide_personal_data_and_neutralise_formulas(): void
    {
        $response = $this->actingAs($this->headUser)->get('/api/v1/reports/employees/export')->assertOk()
            ->assertDownload('employees-2026-03-02.csv');
        $csv = $response->streamedContent();

        $this->assertCount(3, array_filter(explode("\n", trim($csv))));
        $this->assertStringContainsString($this->member->employee_number, $csv);
        $this->assertStringNotContainsString($this->outsider->employee_number, $csv);
        $this->assertStringNotContainsString('0700999', $csv);
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertDatabaseHas('audit_logs', ['action' => 'report.exported', 'user_id' => $this->headUser->id]);

        $this->actingAs($this->userWithRole(RoleName::Supervisor))
            ->getJson('/api/v1/reports/employees/export')->assertForbidden();
        $this->assertSame('-5', Csv::safe(-5));
        $this->assertSame("'@x", Csv::safe('@x'));
    }

    public function test_every_report_can_be_exported(): void
    {
        $this->actingAs($this->superAdmin())->get('/api/v1/reports/audit/export')->assertOk()->streamedContent();

        foreach (['leave-applications', 'leave-balances', 'recruitment', 'onboarding', 'hr-requests'] as $report) {
            $content = $this->actingAs($this->hr)->get("/api/v1/reports/{$report}/export")->assertOk()->streamedContent();
            $this->assertNotSame('', $content);
        }
    }

    public function test_the_audit_log_is_for_authorised_administrators(): void
    {
        $admin = $this->superAdmin();
        $this->actingAs($admin)->putJson('/api/v1/auth/profile', ['name' => 'Renamed'])->assertOk();

        $this->getJson('/api/v1/audit-logs?action=user.updated')->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.new_values.name', 'Renamed');
        $this->getJson('/api/v1/audit-logs?user=nobody@x')->assertJsonPath('meta.total', 0);
        $this->getJson('/api/v1/audit-logs?from=2026-03-03')->assertJsonPath('meta.total', 0);
        $this->getJson('/api/v1/audit-logs/actions')->assertOk();

        foreach ([$this->hr, $this->headUser] as $user) {
            $this->actingAs($user)->getJson('/api/v1/audit-logs')->assertForbidden();
        }
    }
}
