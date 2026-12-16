<?php

namespace Tests\Feature;

use App\Enums\RoleName;
use App\Models\Employee;
use App\Models\HrRequest;
use App\Models\JobVacancy;
use Tests\TestCase;

/** Records are addressed by a readable reference instead of a bare number. */
class ReferenceTest extends TestCase
{
    public function test_an_employee_is_found_by_employee_number(): void
    {
        $this->actingAs($this->userWithRole(RoleName::HrAdministrator));
        $employee = Employee::factory()->create(['employee_number' => 'EMP-0042']);

        $this->getJson('/api/v1/employees/EMP-0042')->assertOk()
            ->assertJsonPath('data.id', $employee->id)
            ->assertJsonPath('data.reference', 'EMP-0042');
        // Links sent before references existed still open.
        $this->getJson("/api/v1/employees/{$employee->id}")->assertOk()->assertJsonPath('data.reference', 'EMP-0042');
        $this->getJson('/api/v1/employees/EMP-9999')->assertNotFound();
        $this->getJson('/api/v1/employees')->assertJsonPath('data.0.reference', 'EMP-0042');
    }

    public function test_awkward_employee_numbers_still_make_an_address(): void
    {
        $this->actingAs($this->userWithRole(RoleName::HrAdministrator));
        $slashed = Employee::factory()->create(['employee_number' => 'PKL/HR/007']);
        $digits = Employee::factory()->create(['employee_number' => '1023']);

        $this->assertSame('PKL~HR~007', $slashed->reference());
        $this->getJson('/api/v1/employees/PKL~HR~007')->assertOk()->assertJsonPath('data.id', $slashed->id);

        // Digits alone could be mistaken for a record id, so they are marked.
        $this->assertSame('~1023', $digits->reference());
        $this->getJson('/api/v1/employees/~1023')->assertOk()->assertJsonPath('data.id', $digits->id);
        $this->getJson('/api/v1/employees/1023')->assertNotFound();
    }

    public function test_a_reference_opens_nothing_the_viewer_could_not_open(): void
    {
        Employee::factory()->create(['employee_number' => 'EMP-0077']);
        $this->actingAs($this->userWithRole(RoleName::Employee));

        $this->getJson('/api/v1/employees/EMP-0077')->assertNotFound();
    }

    public function test_other_records_carry_a_prefix_and_year(): void
    {
        $this->travelTo('2026-03-02 09:00:00');
        $this->actingAs($this->userWithRole(RoleName::HrAdministrator));
        $worker = $this->userWithRole(RoleName::Employee);
        Employee::factory()->create(['user_id' => $worker->id]);

        $this->actingAs($worker);
        $id = $this->postJson('/api/v1/hr-requests', [
            'type' => 'employment_confirmation', 'subject' => 'Letter', 'details' => 'A letter, please.',
        ])->assertCreated()->json('data.id');

        $reference = sprintf('REQ-2026-%04d', $id);
        $this->assertSame($reference, HrRequest::findOrFail($id)->reference());
        $this->getJson("/api/v1/hr-requests/{$reference}")->assertOk()->assertJsonPath('data.reference', $reference);

        // The year and the kind of record have to match.
        $this->getJson(sprintf('/api/v1/hr-requests/REQ-2025-%04d', $id))->assertNotFound();
        $this->getJson(sprintf('/api/v1/hr-requests/LV-2026-%04d', $id))->assertNotFound();
        $this->assertSame(0, JobVacancy::idFromReference($reference));
    }
}
