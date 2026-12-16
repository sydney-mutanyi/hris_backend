<?php

namespace Tests\Feature;

use App\Enums\RoleName;
use App\Models\Asset;
use App\Models\Employee;
use App\Models\Equipment;
use App\Models\User;
use Tests\TestCase;

class AssetTest extends TestCase
{
    private User $hr;

    private User $workerUser;

    private Employee $worker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-03-02 09:00:00');
        $this->hr = $this->userWithRole(RoleName::HrOfficer);
        $this->workerUser = $this->userWithRole(RoleName::Employee);
        $this->worker = Employee::factory()->create(['user_id' => $this->workerUser->id]);
    }

    private function add(User $as, array $extra = [])
    {
        return $this->actingAs($as)->postJson('/api/v1/assets', [
            'name' => 'Dell Latitude 5440', 'category' => 'laptop', 'make' => 'Dell', 'model' => 'Latitude 5440',
            'serial_number' => 'SN-1001', 'condition' => 'new', 'purchased_on' => '2026-01-15',
            'purchase_cost' => 1250.5, 'warranty_expires_on' => '2027-01-15', ...$extra,
        ]);
    }

    public function test_assets_get_sequential_tags(): void
    {
        $this->add($this->hr)->assertCreated()->assertJsonPath('data.tag', 'AST-0001')->assertJsonPath('data.status', 'available');
        $this->add($this->hr, ['serial_number' => 'SN-1002'])->assertCreated()->assertJsonPath('data.tag', 'AST-0002');
    }

    public function test_serial_numbers_are_unique(): void
    {
        $this->add($this->hr)->assertCreated();
        $this->add($this->hr)->assertUnprocessable()->assertJsonValidationErrors('serial_number');
    }

    public function test_staff_without_permission_cannot_see_or_change_the_register(): void
    {
        $this->add($this->workerUser)->assertForbidden();
        $this->actingAs($this->workerUser)->getJson('/api/v1/assets')->assertForbidden();
        $this->actingAs($this->workerUser)->getJson('/api/v1/assets/summary')->assertForbidden();
    }

    public function test_issue_and_return_cycle_updates_status_and_history(): void
    {
        $id = $this->add($this->hr)->json('data.id');

        $this->actingAs($this->hr)->postJson("/api/v1/assets/{$id}/assign", [
            'employee_id' => $this->worker->id, 'assigned_on' => '2026-03-02',
        ])->assertOk()->assertJsonPath('data.status', 'assigned')->assertJsonPath('data.holder.id', $this->worker->id);

        // The same issue shows on the employee's own equipment list.
        $this->actingAs($this->workerUser)->getJson("/api/v1/employees/{$this->worker->id}/equipment")
            ->assertOk()->assertJsonPath('data.0.item', 'Dell Latitude 5440 (AST-0001)');

        $this->actingAs($this->hr)->postJson("/api/v1/assets/{$id}/assign", [
            'employee_id' => $this->worker->id, 'assigned_on' => '2026-03-02',
        ])->assertUnprocessable();

        $this->actingAs($this->hr)->postJson("/api/v1/assets/{$id}/return", [
            'returned_on' => '2026-03-02', 'condition' => 'fair', 'outcome' => 'in_repair',
        ])->assertOk()->assertJsonPath('data.status', 'in_repair')->assertJsonPath('data.condition', 'fair')
            ->assertJsonPath('data.holder', null);

        $this->actingAs($this->hr)->getJson("/api/v1/assets/{$id}")
            ->assertJsonPath('data.history.0.condition_in', 'fair')->assertJsonCount(1, 'data.history');

        $this->assertDatabaseHas('audit_logs', ['action' => 'asset.issued']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'asset.returned']);
    }

    public function test_nobody_issues_company_property_to_themselves(): void
    {
        $hrEmployee = Employee::factory()->create(['user_id' => $this->hr->id]);
        $id = $this->add($this->hr)->json('data.id');

        $this->actingAs($this->hr)->postJson("/api/v1/assets/{$id}/assign", [
            'employee_id' => $hrEmployee->id, 'assigned_on' => '2026-03-02',
        ])->assertUnprocessable()->assertJsonValidationErrors('employee_id');
    }

    public function test_return_cannot_precede_the_issue(): void
    {
        $id = $this->add($this->hr)->json('data.id');
        $this->actingAs($this->hr)->postJson("/api/v1/assets/{$id}/assign", [
            'employee_id' => $this->worker->id, 'assigned_on' => '2026-03-02',
        ])->assertOk();

        $this->actingAs($this->hr)->postJson("/api/v1/assets/{$id}/return", [
            'returned_on' => '2026-03-01', 'condition' => 'good',
        ])->assertUnprocessable()->assertJsonValidationErrors('returned_on');
    }

    public function test_an_issued_item_cannot_be_written_off_until_returned(): void
    {
        $id = $this->add($this->hr)->json('data.id');
        $this->actingAs($this->hr)->postJson("/api/v1/assets/{$id}/assign", [
            'employee_id' => $this->worker->id, 'assigned_on' => '2026-03-02',
        ])->assertOk();

        $this->actingAs($this->hr)->postJson("/api/v1/assets/{$id}/status", ['status' => 'lost', 'reason' => 'Stolen'])
            ->assertUnprocessable();
    }

    public function test_retiring_needs_a_reason_and_is_final(): void
    {
        $id = $this->add($this->hr)->json('data.id');

        $this->actingAs($this->hr)->postJson("/api/v1/assets/{$id}/status", ['status' => 'retired'])
            ->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->actingAs($this->hr)->postJson("/api/v1/assets/{$id}/status", ['status' => 'retired', 'reason' => 'Beyond repair'])
            ->assertOk()->assertJsonPath('data.status', 'retired');
        $this->actingAs($this->hr)->postJson("/api/v1/assets/{$id}/status", ['status' => 'available'])->assertUnprocessable();
        $this->actingAs($this->hr)->putJson("/api/v1/assets/{$id}", ['name' => 'x', 'category' => 'laptop', 'condition' => 'good'])
            ->assertUnprocessable();
    }

    public function test_collecting_on_the_exit_checklist_frees_the_asset(): void
    {
        $id = $this->add($this->hr)->json('data.id');
        $this->actingAs($this->hr)->postJson("/api/v1/assets/{$id}/assign", [
            'employee_id' => $this->worker->id, 'assigned_on' => '2026-03-02',
        ])->assertOk();

        Equipment::where('asset_id', $id)->first()->update(['returned_on' => '2026-03-02']);
        $this->assertSame('available', Asset::find($id)->status);
    }

    public function test_list_filters_by_holder_and_search(): void
    {
        $one = $this->add($this->hr)->json('data.id');
        $this->add($this->hr, ['name' => 'Office chair', 'category' => 'furniture', 'serial_number' => null])->assertCreated();
        $this->actingAs($this->hr)->postJson("/api/v1/assets/{$one}/assign", [
            'employee_id' => $this->worker->id, 'assigned_on' => '2026-03-02',
        ])->assertOk();

        $this->actingAs($this->hr)->getJson('/api/v1/assets?employee_id='.$this->worker->id)->assertJsonCount(1, 'data');
        $this->actingAs($this->hr)->getJson('/api/v1/assets?search=chair')->assertJsonCount(1, 'data');
        $this->actingAs($this->hr)->getJson('/api/v1/assets/summary')->assertJsonPath('data.assigned', 1)->assertJsonPath('data.available', 1);
    }
}
