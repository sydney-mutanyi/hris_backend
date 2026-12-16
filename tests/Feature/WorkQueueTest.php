<?php

namespace Tests\Feature;

use App\Enums\RoleName;
use App\Models\Employee;

/** One list of what waits for a person to act on for others. */
class WorkQueueTest extends LeaveTestCase
{
    private function queue($user, bool $count = false)
    {
        return $this->actingAs($user)->getJson('/api/v1/work-queue'.($count ? '?count=1' : ''))->assertOk();
    }

    private function section($response, string $key): ?array
    {
        return collect($response->json('data.sections'))->firstWhere('key', $key);
    }

    public function test_staff_without_duties_have_an_empty_queue(): void
    {
        $this->queue($this->workerUser)->assertJsonPath('data.total', 0)->assertJsonPath('data.sections', []);
    }

    public function test_a_supervisor_sees_their_teams_leave_but_not_their_own(): void
    {
        $this->policy(steps: ['supervisor']);
        $id = $this->apply('2026-03-09', '2026-03-10')->assertCreated()->json('data.id');
        $this->apply('2026-03-16', '2026-03-17', as: $this->bossUser)->assertCreated();

        $leave = $this->section($this->queue($this->bossUser), 'leave');
        $this->assertSame(1, $leave['count']);
        $this->assertSame($this->worker->full_name, $leave['items'][0]['title']);
        $this->assertSame('/leave/'.$this->application($id)->reference(), $leave['items'][0]['link']);

        // The head acts on the supervisor's leave instead.
        $this->assertSame(1, $this->section($this->queue($this->headUser), 'leave')['count']);
    }

    public function test_hr_sees_requests_and_training_from_others_only(): void
    {
        [$hrWithRecordUser] = $this->staff(RoleName::HrOfficer);

        $this->actingAs($this->workerUser)->postJson('/api/v1/hr-requests', [
            'type' => 'enquiry', 'subject' => 'Payslip', 'details' => 'Where is it?',
        ])->assertCreated();
        $this->actingAs($hrWithRecordUser)->postJson('/api/v1/hr-requests', [
            'type' => 'enquiry', 'subject' => 'Mine', 'details' => 'Own request',
        ])->assertCreated();
        $this->actingAs($this->workerUser)->postJson('/api/v1/training-records', [
            'title' => 'First aid', 'kind' => 'course',
        ])->assertCreated();

        $mine = $this->queue($hrWithRecordUser);
        $this->assertSame(1, $this->section($mine, 'hr_requests')['count']);
        $this->assertSame('Payslip', $this->section($mine, 'hr_requests')['items'][0]['detail']);
        $this->assertSame(1, $this->section($mine, 'training')['count']);
        $this->assertNull($this->section($mine, 'incidents'));

        // Counts alone, for the menu badge: both requests, as neither is this HR user's own, and the training.
        $counted = $this->queue($this->hrUser, count: true);
        $this->assertSame(3, $counted->json('data.total'));
        $this->assertSame([], $this->section($counted, 'hr_requests')['items']);
    }

    public function test_incident_reports_wait_for_hr_administrators(): void
    {
        $hrAdmin = $this->userWithRole(RoleName::HrAdministrator);
        $this->actingAs($this->bossUser)->postJson('/api/v1/cases/reports', [
            'employee_id' => $this->worker->id, 'title' => 'Late', 'details' => 'Again',
        ])->assertCreated();

        $incidents = $this->section($this->queue($hrAdmin), 'incidents');
        $this->assertSame(1, $incidents['count']);
        $this->assertSame($this->worker->full_name, $incidents['items'][0]['title']);
        $this->assertNull($this->section($this->queue($this->bossUser), 'incidents'));
        $this->assertInstanceOf(Employee::class, $this->worker);
    }
}
