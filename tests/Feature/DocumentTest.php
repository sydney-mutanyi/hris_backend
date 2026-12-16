<?php

namespace Tests\Feature;

use App\Enums\RoleName;
use App\Models\DocumentCategory;
use App\Models\Employee;
use App\Models\EmployeeDocument;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DocumentTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function pdf(string $name = 'contract.pdf'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF");
    }

    private function upload(Employee $employee, DocumentCategory $category, array $extra = [])
    {
        return $this->post("/api/v1/employees/{$employee->id}/documents", [
            'document_category_id' => $category->id, 'title' => 'Contract', 'file' => $this->pdf(), ...$extra,
        ], ['Accept' => 'application/json']);
    }

    private function category(array $attributes = []): DocumentCategory
    {
        return DocumentCategory::create(['name' => 'Cat '.uniqid(), ...$attributes]);
    }

    public function test_hr_uploads_to_private_storage_without_revealing_the_path(): void
    {
        $employee = Employee::factory()->create();

        $response = $this->actingAs($this->userWithRole(RoleName::HrOfficer))
            ->upload($employee, $this->category())->assertCreated()
            ->assertJsonPath('data.original_name', 'contract.pdf')
            ->assertJsonMissingPath('data.path')->assertJsonMissingPath('data.disk');

        $document = EmployeeDocument::findOrFail($response->json('data.id'));
        Storage::disk('local')->assertExists($document->path);
        $this->assertStringNotContainsString('contract', $document->path);
        $this->assertDatabaseHas('audit_logs', ['action' => 'document.uploaded']);
    }

    public function test_dangerous_or_oversized_files_and_missing_expiry_are_refused(): void
    {
        $this->actingAs($this->userWithRole(RoleName::HrOfficer));
        $employee = Employee::factory()->create();
        $category = $this->category(['requires_expiry' => true]);
        $expiry = ['expires_on' => '2030-01-01'];

        // A real upload, so the type is read from the content as it is in production.
        $disguised = tempnam(sys_get_temp_dir(), 'doc');
        file_put_contents($disguised, '<!DOCTYPE html><html><script>alert(1)</script></html>');

        foreach ([
            UploadedFile::fake()->createWithContent('shell.php', '<?php echo 1;'),
            new UploadedFile($disguised, 'page.pdf', 'application/pdf', null, true),
            $this->pdf('contract.exe'),
            UploadedFile::fake()->create('big.pdf', 10241, 'application/pdf'),
        ] as $file) {
            $this->upload($employee, $category, [...$expiry, 'file' => $file])
                ->assertStatus(422)->assertJsonValidationErrors('file');
        }

        $this->upload($employee, $category)->assertStatus(422)->assertJsonValidationErrors('expires_on');
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_viewing_is_the_same_attachment_under_the_same_permission_and_logged_as_a_view(): void
    {
        $user = $this->userWithRole();
        $employee = Employee::factory()->create(['user_id' => $user->id]);
        $hr = $this->userWithRole(RoleName::HrAdministrator);
        $id = $this->actingAs($hr)->upload($employee, $this->category())->json('data.id');
        $url = "/api/v1/employees/{$employee->id}/documents/{$id}/download?view=1";

        $this->actingAs($user)->get($url)->assertOk()->assertDownload('contract.pdf');
        $this->assertDatabaseHas('audit_logs', ['action' => 'document.viewed', 'user_id' => $user->id]);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'document.downloaded', 'user_id' => $user->id]);

        $this->actingAs($this->userWithRole())->getJson($url)->assertNotFound();
    }

    public function test_downloads_are_authorised_attached_and_audited(): void
    {
        $user = $this->userWithRole();
        $employee = Employee::factory()->create(['user_id' => $user->id]);
        $hr = $this->userWithRole(RoleName::HrAdministrator);
        $id = $this->actingAs($hr)->upload($employee, $this->category())->json('data.id');
        $url = "/api/v1/employees/{$employee->id}/documents/{$id}/download";

        $response = $this->actingAs($user)->get($url)->assertOk()->assertDownload('contract.pdf');
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'document.downloaded', 'user_id' => $user->id]);

        // Another employee, and a supervisor without document permission.
        $this->actingAs($this->userWithRole())->getJson($url)->assertNotFound();
        $bossUser = $this->userWithRole(RoleName::Supervisor);
        $boss = Employee::factory()->create(['user_id' => $bossUser->id]);
        $employee->update(['manager_id' => $boss->id]);
        $this->actingAs($bossUser)->getJson($url)->assertForbidden();
        $this->actingAs($this->superAdmin())->get($url)->assertOk();

        // A document cannot be reached through another employee's address.
        $other = Employee::factory()->create();
        $this->actingAs($hr)->getJson("/api/v1/employees/{$other->id}/documents/{$id}/download")->assertNotFound();
    }

    public function test_hr_only_categories_are_hidden_from_the_employee(): void
    {
        $user = $this->userWithRole(RoleName::HrOfficer);
        $own = Employee::factory()->create(['user_id' => $user->id]);
        $hidden = $this->category(['visible_to_employee' => false]);
        $id = $this->actingAs($this->userWithRole(RoleName::HrAdministrator))->upload($own, $hidden)->json('data.id');
        $this->getJson("/api/v1/employees/{$own->id}/documents")->assertJsonCount(1, 'data');

        // Even an HR officer cannot read the restricted part of their own file.
        $this->actingAs($user)->getJson("/api/v1/employees/{$own->id}/documents")->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/employees/{$own->id}/documents/{$id}/download")->assertNotFound();
        // They may hand documents in, but never into a category hidden from them, nor take one out.
        $this->upload($own, $hidden)->assertStatus(422);
        $this->deleteJson("/api/v1/employees/{$own->id}/documents/{$id}")->assertNotFound();
    }

    public function test_replacing_and_removing_keeps_history(): void
    {
        $this->actingAs($this->userWithRole(RoleName::HrAdministrator));
        $employee = Employee::factory()->create();
        $category = $this->category();
        $first = $this->upload($employee, $category)->json('data.id');
        $second = $this->upload($employee, $category, ['replaces_id' => $first])->assertCreated()->json('data.id');

        $this->upload($employee, $category, ['replaces_id' => $first])->assertStatus(422);
        $rows = collect($this->getJson("/api/v1/employees/{$employee->id}/documents")->json('data'))->keyBy('id');
        $this->assertTrue($rows[$first]['is_superseded']);
        $this->assertFalse($rows[$second]['is_superseded']);
        $this->assertCount(2, Storage::disk('local')->allFiles());

        $this->deleteJson("/api/v1/employees/{$employee->id}/documents/{$second}")->assertOk();
        $this->assertSoftDeleted('employee_documents', ['id' => $second]);
        $this->assertCount(2, Storage::disk('local')->allFiles());
    }

    public function test_categories_are_managed_only_with_permission(): void
    {
        $body = ['name' => 'Medical', 'visible_to_employee' => false, 'requires_expiry' => true];

        $this->actingAs($this->userWithRole())->getJson('/api/v1/document-categories')->assertOk();
        $this->postJson('/api/v1/document-categories', $body)->assertForbidden();
        $this->actingAs($this->userWithRole(RoleName::HrOfficer))
            ->postJson('/api/v1/document-categories', $body)->assertCreated();
        $this->postJson('/api/v1/document-categories', $body)->assertStatus(422);
    }
}
