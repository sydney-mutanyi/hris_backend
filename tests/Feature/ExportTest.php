<?php

namespace Tests\Feature;

use App\Enums\RoleName;
use App\Models\Department;
use App\Models\Employee;
use App\Models\PerformanceCycle;
use App\Models\PerformanceReview;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\ExportService;
use Illuminate\Support\Facades\Storage;
use OpenSpout\Reader\XLSX\Reader;
use Tests\TestCase;

class ExportTest extends TestCase
{
    private User $hr;

    private User $headUser;

    private User $memberUser;

    private Employee $member;

    private Employee $outsider;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-03-02 09:00:00');
        $this->hr = $this->userWithRole(RoleName::HrAdministrator);
        $department = Department::factory()->create(['name' => 'ICT']);
        $this->headUser = $this->userWithRole(RoleName::DepartmentHead);
        $head = Employee::factory()->create(['user_id' => $this->headUser->id, 'department_id' => $department->id]);
        $department->update(['head_employee_id' => $head->id]);
        $this->memberUser = $this->userWithRole();
        $this->member = Employee::factory()->create([
            'user_id' => $this->memberUser->id, 'department_id' => $department->id,
            'first_name' => '=1+1', 'last_name' => 'Wanjiru', 'national_id_number' => '33445566',
        ]);
        $this->outsider = Employee::factory()->create();
    }

    /** @return array<string, list<list<mixed>>> sheet name => rows */
    private function workbook(string $url): array
    {
        $response = $this->get($url)->assertOk();
        $path = $response->baseResponse->getFile()->getPathname();
        $reader = new Reader;
        $reader->open($path);
        $sheets = [];

        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $sheets[$sheet->getName()][] = $row->toArray();
            }
        }

        $reader->close();
        unlink($path);

        return $sheets;
    }

    private function text(array $sheets): string
    {
        return json_encode($sheets, JSON_PARTIAL_OUTPUT_ON_ERROR);
    }

    public function test_every_report_downloads_as_pdf_and_excel(): void
    {
        $admin = $this->superAdmin();
        $admin->assignRole(RoleName::HrAdministrator->value);
        $this->actingAs($admin);
        $names = array_column($this->getJson('/api/v1/reports')->json('data.reports'), 'name');
        $this->assertCount(14, $names);

        foreach ($names as $name) {
            $this->travel(1)->minutes();
            $pdf = $this->get("/api/v1/reports/{$name}/export?format=pdf")->assertOk()
                ->assertHeader('Content-Type', 'application/pdf')
                ->assertDownload("{$name}-2026-03-02.pdf")->streamedContent();
            $this->assertStringStartsWith('%PDF', $pdf, $name);
            $this->assertStringContainsString('Pavicon Kenya Limited', $this->text($this->workbook("/api/v1/reports/{$name}/export?format=xlsx")), $name);
        }

        $this->assertDatabaseHas('audit_logs', ['action' => 'report.exported', 'user_id' => $admin->id]);
    }

    public function test_spreadsheets_are_scoped_and_never_run_typed_text(): void
    {
        $this->actingAs($this->headUser);
        $sheets = $this->workbook('/api/v1/reports/employees/export?format=xlsx');
        $rows = collect(reset($sheets));

        $this->assertNotNull($rows->first(fn (array $r) => str_starts_with((string) ($r[1] ?? ''), '=1+1 ')));
        $this->assertStringNotContainsString($this->outsider->employee_number, $this->text($sheets));
        $this->assertStringNotContainsString('33445566', $this->text($sheets));

        $this->get('/api/v1/reports/users/export?format=pdf')->assertForbidden();
        $this->getJson('/api/v1/reports/employees/export?format=exe')->assertUnprocessable();
        $this->actingAs($this->memberUser)->get('/api/v1/reports/employees/export?format=pdf')->assertForbidden();
    }

    public function test_a_report_too_long_for_a_pdf_is_refused_with_advice(): void
    {
        $this->expectExceptionMessage('download it as Excel');
        app(ExportService::class)->ensureFitsPdf(ExportService::PDF_ROW_LIMIT + 1);
    }

    public function test_an_uploaded_logo_is_used_in_a_pdf(): void
    {
        Storage::fake('local');
        $image = imagecreatetruecolor(40, 20);

        foreach (['png' => 'imagepng', 'webp' => 'imagewebp'] as $type => $write) {
            ob_start();
            $write($image);
            Storage::disk('local')->put("branding/logo.{$type}", ob_get_clean());
            SystemSetting::write('branding', ['logo_path' => "branding/logo.{$type}"]);

            $pdf = $this->actingAs($this->hr)->get('/api/v1/reports/employees/export?format=pdf')->assertOk()->streamedContent();
            $this->assertStringContainsString('/Subtype /Image', $pdf, $type);
        }
    }

    public function test_rows_lead_to_their_full_record(): void
    {
        $this->actingAs($this->hr)->getJson('/api/v1/reports/employees')->assertOk()
            ->assertJsonPath('data.0.link.name', 'employee')
            ->assertJsonPath('data.0.link.params.id', $this->outsider->reference());
        $this->getJson('/api/v1/reports/headcount')->assertOk()->assertJsonPath('data.0.link', null);
        // The link is for the screen; files hold only the report's columns.
        $this->assertStringNotContainsString('performance-review', $this->get('/api/v1/reports/employees/export')->streamedContent());
    }

    public function test_employees_download_their_own_documents(): void
    {
        $this->actingAs($this->memberUser);
        $base = "/api/v1/employees/{$this->member->id}/exports";

        $this->assertStringStartsWith('%PDF', $this->get("{$base}/employment-record")->assertOk()->streamedContent());
        $this->assertStringContainsString('33445566', $this->text($this->workbook("{$base}/employment-record?format=xlsx")));
        $this->assertStringStartsWith('%PDF', $this->get("{$base}/leave-statement?year=2026")->assertOk()->streamedContent());
        $this->assertArrayHasKey('Applications', $this->workbook("{$base}/leave-statement?format=xlsx"));
        $this->assertDatabaseHas('audit_logs', ['action' => 'record.exported', 'user_id' => $this->memberUser->id]);

        // Other people's records are not even visible.
        $this->get("/api/v1/employees/{$this->outsider->id}/exports/employment-record")->assertNotFound();
        $this->get("/api/v1/employees/{$this->outsider->id}/exports/leave-statement")->assertNotFound();
    }

    public function test_others_need_reach_and_permission_and_see_no_more_than_on_screen(): void
    {
        $base = "/api/v1/employees/{$this->member->id}/exports";

        // A head may export, but personal details stay closed to them.
        $text = $this->text($this->actingAs($this->headUser)->workbook("{$base}/employment-record?format=xlsx"));
        $this->assertStringNotContainsString('33445566', $text);
        $this->assertStringNotContainsString('Employment history', $text);
        $this->get("/api/v1/employees/{$this->outsider->id}/exports/employment-record")->assertNotFound();

        $this->assertStringContainsString('33445566', $this->text($this->actingAs($this->hr)->workbook("{$base}/employment-record?format=xlsx")));

        $supervisor = $this->userWithRole(RoleName::Supervisor);
        $own = Employee::factory()->create(['user_id' => $supervisor->id]);
        $this->member->update(['manager_id' => $own->id]);
        $this->actingAs($supervisor)->get("{$base}/employment-record")->assertForbidden();
    }

    public function test_an_appraisal_downloads_only_once_finalised(): void
    {
        $cycle = PerformanceCycle::create(['name' => '2026', 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31']);
        $cycle->forceFill(['status' => 'open', 'scale' => [['value' => 1, 'label' => 'Low'], ['value' => 2, 'label' => 'High']]])->save();
        $review = (new PerformanceReview)->forceFill([
            'performance_cycle_id' => $cycle->id, 'employee_id' => $this->member->id, 'stage' => 'supervisor',
            'supervisor_summary' => 'Draft words',
        ]);
        $review->save();
        $url = "/api/v1/performance/reviews/{$review->id}/export";

        $this->actingAs($this->memberUser)->getJson($url)->assertUnprocessable();

        $review->forceFill(['stage' => 'completed', 'final_score' => 1.8, 'final_rating' => 'High'])->save();
        $this->assertStringStartsWith('%PDF', $this->get($url)->assertOk()->streamedContent());
        $this->assertStringContainsString('Draft words', $this->text($this->workbook("{$url}?format=xlsx")));
        $this->actingAs($this->userWithRole())->get($url)->assertNotFound();
    }
}
