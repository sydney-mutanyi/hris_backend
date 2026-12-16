<?php

namespace Tests\Feature;

use App\Enums\RoleName;
use App\Models\Employee;
use App\Models\ProfileChangeRequest;
use App\Models\User;
use Tests\TestCase;

class ProfileChangeTest extends TestCase
{
    private User $hr;

    private User $staffUser;

    private Employee $staff;

    protected function setUp(): void
    {
        parent::setUp();
        $this->hr = $this->userWithRole(RoleName::HrAdministrator);
        $this->staffUser = $this->userWithRole(RoleName::Employee);
        $this->staff = Employee::factory()->create(['user_id' => $this->staffUser->id, 'personal_phone' => '0700000000']);
    }

    private function ask(array $data)
    {
        return $this->actingAs($this->staffUser)->postJson("/api/v1/employees/{$this->staff->id}/change-requests", $data);
    }

    public function test_an_approved_change_updates_details_and_contacts(): void
    {
        $this->ask([
            'personal' => ['personal_phone' => '0711111111', 'residential_address' => 'Nairobi'],
            'emergency_contacts' => [['name' => 'Jane', 'relationship' => 'Sister', 'phone' => '0722222222']],
            'note' => 'New number',
        ])->assertCreated()->assertJsonPath('data.previous.personal.personal_phone', '0700000000');

        // Nothing changes until HR agrees.
        $this->assertSame('0700000000', $this->staff->refresh()->personal_phone);
        $this->ask(['personal' => ['personal_phone' => '0733333333']])->assertStatus(422);

        $id = ProfileChangeRequest::firstOrFail()->id;
        $this->actingAs($this->hr)->getJson('/api/v1/profile-changes')->assertOk()->assertJsonCount(1, 'data');
        $this->postJson("/api/v1/profile-changes/{$id}/approve")->assertOk()->assertJsonPath('data.status', 'approved');

        $this->staff->refresh();
        $this->assertSame('0711111111', $this->staff->personal_phone);
        $this->assertSame('Nairobi', $this->staff->residential_address);
        $this->assertSame('Jane', $this->staff->emergencyContacts()->first()->name);
    }

    public function test_an_unchanged_request_is_refused_and_others_cannot_ask_or_decide(): void
    {
        $this->ask(['personal' => ['personal_phone' => '0700000000']])->assertStatus(422);

        $this->actingAs($this->hr)->postJson("/api/v1/employees/{$this->staff->id}/change-requests", [
            'personal' => ['personal_phone' => '0799999999'],
        ])->assertForbidden();

        $this->ask(['personal' => ['personal_phone' => '0711111111']])->assertCreated();
        $id = ProfileChangeRequest::firstOrFail()->id;
        $this->actingAs($this->staffUser)->postJson("/api/v1/profile-changes/{$id}/approve")->assertForbidden();
    }

    public function test_a_rejected_change_needs_a_reason_and_leaves_details_alone(): void
    {
        $this->ask(['personal' => ['personal_phone' => '0711111111']])->assertCreated();
        $id = ProfileChangeRequest::firstOrFail()->id;

        $this->actingAs($this->hr)->postJson("/api/v1/profile-changes/{$id}/reject")->assertStatus(422);
        $this->postJson("/api/v1/profile-changes/{$id}/reject", ['comment' => 'Wrong number'])->assertOk();
        $this->assertSame('0700000000', $this->staff->refresh()->personal_phone);
    }

    public function test_the_employee_can_withdraw_a_pending_change(): void
    {
        $this->ask(['personal' => ['personal_phone' => '0711111111']])->assertCreated();
        $id = ProfileChangeRequest::firstOrFail()->id;

        $this->postJson("/api/v1/profile-changes/{$id}/withdraw")->assertOk()->assertJsonPath('data.status', 'withdrawn');
        $this->ask(['personal' => ['personal_phone' => '0722222222']])->assertCreated();
    }
}
