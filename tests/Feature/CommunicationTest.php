<?php

namespace Tests\Feature;

use App\Enums\RoleName;
use App\Models\Department;
use App\Models\DocumentCategory;
use App\Models\Employee;
use App\Models\NotificationDelivery;
use App\Models\User;
use App\Notifications\AppNotification;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CommunicationTest extends TestCase
{
    private User $hr;

    private User $worker;

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-03-02 09:00:00');
        Storage::fake('local');
        $this->hr = $this->userWithRole(RoleName::HrAdministrator);
        $this->worker = $this->userWithRole(RoleName::Employee);
        $this->employee = Employee::factory()->create(['user_id' => $this->worker->id]);
    }

    private function pdf(string $name): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, '%PDF-1.4');
    }

    private function request(): int
    {
        return $this->actingAs($this->worker)->post('/api/v1/hr-requests', [
            'type' => 'employment_letter', 'subject' => 'Letter for bank', 'details' => 'Please provide a letter.',
        ], ['Accept' => 'application/json'])->assertCreated()->json('data.id');
    }

    public function test_a_request_is_processed_and_answered_with_a_private_document(): void
    {
        $id = $this->request();
        $url = "/api/v1/hr-requests/{$id}";
        $this->assertSame(1, $this->hr->notifications()->count());

        $this->actingAs($this->hr)->getJson('/api/v1/hr-requests?view=all')->assertJsonPath('meta.total', 1);
        $this->patchJson("{$url}/status", ['status' => 'in_progress'])->assertOk();
        $this->postJson("{$url}/comments", ['body' => 'Check salary file', 'is_internal' => true])->assertCreated();
        $this->postJson("{$url}/comments", ['body' => 'Ready tomorrow'])->assertCreated();
        $this->post("{$url}/response", ['file' => $this->pdf('letter.pdf')], ['Accept' => 'application/json'])->assertOk();
        $this->patchJson("{$url}/status", ['status' => 'resolved'])->assertOk()->assertJsonCount(2, 'data.comments');

        $this->actingAs($this->worker)->getJson($url)->assertOk()
            ->assertJsonCount(1, 'data.comments')
            ->assertJsonPath('data.next_statuses', []);
        $this->assertStringNotContainsString('salary file', $this->getJson($url)->getContent());
        $this->get("{$url}/documents/response")->assertOk()->assertDownload('letter.pdf');
        $this->postJson("{$url}/comments", ['body' => 'x', 'is_internal' => true])->assertForbidden();
        $this->patchJson("{$url}/status", ['status' => 'in_progress'])->assertForbidden();
        $this->assertSame(4, $this->worker->notifications()->count());
    }

    public function test_requests_are_private_and_nobody_handles_their_own(): void
    {
        $id = $this->request();
        $url = "/api/v1/hr-requests/{$id}";

        foreach ([$this->userWithRole(RoleName::Supervisor), $this->superAdmin()] as $user) {
            $this->actingAs($user)->getJson($url)->assertNotFound();
            $this->getJson('/api/v1/hr-requests?view=all')->assertForbidden();
            $this->get("{$url}/documents/attachment", ['Accept' => 'application/json'])->assertNotFound();
        }

        $this->employee->forceFill(['user_id' => $this->hr->id])->save();
        $this->actingAs($this->hr->fresh())->patchJson("{$url}/status", ['status' => 'resolved'])->assertForbidden();
    }

    public function test_a_requester_may_cancel_only_while_open(): void
    {
        $id = $this->request();

        $this->actingAs($this->worker)->postJson("/api/v1/hr-requests/{$id}/cancel")->assertOk();
        $this->postJson("/api/v1/hr-requests/{$id}/cancel")->assertStatus(422);
        $this->actingAs($this->hr)->patchJson("/api/v1/hr-requests/{$id}/status", ['status' => 'resolved'])->assertStatus(422);
    }

    public function test_announcements_reach_only_their_audience_once(): void
    {
        $parent = $this->employee->department;
        $child = Department::factory()->create(['parent_id' => $parent->id]);
        $nested = $this->userWithRole();
        Employee::factory()->create(['user_id' => $nested->id, 'department_id' => $child->id]);
        $outsider = $this->userWithRole();
        Employee::factory()->create(['user_id' => $outsider->id]);

        $id = $this->actingAs($this->hr)->postJson('/api/v1/announcements', [
            'title' => 'Office move', 'body' => 'Details', 'department_id' => $parent->id,
        ])->assertCreated()->assertJsonPath('data.state', 'draft')->json('data.id');

        $this->actingAs($this->worker)->getJson('/api/v1/announcements')->assertJsonPath('meta.total', 0);
        $this->actingAs($this->hr)->postJson("/api/v1/announcements/{$id}/publish")->assertOk();
        $this->postJson("/api/v1/announcements/{$id}/publish")->assertStatus(422);

        foreach ([[$this->worker, 1], [$nested, 1], [$outsider, 0]] as [$user, $expected]) {
            $this->actingAs($user)->getJson('/api/v1/announcements')->assertJsonPath('meta.total', $expected);
            $this->assertSame($expected, $user->notifications()->count());
        }

        $this->postJson('/api/v1/announcements', ['title' => 'x', 'body' => 'y'])->assertForbidden();
        $this->getJson('/api/v1/announcements?manage=1')->assertForbidden();
        $this->actingAs($this->hr)->deleteJson("/api/v1/announcements/{$id}")->assertOk();
        $this->actingAs($this->worker)->getJson('/api/v1/announcements')->assertJsonPath('meta.total', 0);
    }

    public function test_turning_email_off_keeps_the_in_app_message(): void
    {
        $this->actingAs($this->worker)->putJson('/api/v1/notification-preferences', [
            'preferences' => [['category' => 'requests', 'email' => false]],
        ])->assertOk();
        $this->getJson('/api/v1/notification-preferences')->assertJsonCount(11, 'data');
        $id = $this->request();

        $this->actingAs($this->hr)->patchJson("/api/v1/hr-requests/{$id}/status", ['status' => 'resolved']);

        $this->assertSame(1, $this->worker->notifications()->count());
        $this->assertSame(0, NotificationDelivery::where('user_id', $this->worker->id)->count());
    }

    public function test_expiry_warnings_are_sent_once_per_threshold(): void
    {
        $this->employee->forceFill(['contract_end_on' => '2026-03-30'])->save();
        $hidden = DocumentCategory::create(['name' => 'HR only', 'visible_to_employee' => false]);
        $this->employee->documents()->create([
            'document_category_id' => $hidden->id, 'title' => 'Permit', 'disk' => 'local', 'path' => 'x',
            'original_name' => 'x.pdf', 'mime_type' => 'application/pdf', 'size' => 1, 'checksum' => 'x',
            'expires_on' => '2026-03-05', 'uploaded_by' => $this->hr->id,
        ]);

        $this->artisan('hr:expiry-alerts')->expectsOutputToContain('Warnings sent: 2')->assertSuccessful();
        $this->artisan('hr:expiry-alerts')->expectsOutputToContain('Warnings sent: 0');

        $titles = fn (User $u) => $u->notifications()->get()->pluck('data.title')->sort()->values()->all();
        $this->assertSame(['Contract ending', 'Document expiring'], $titles($this->hr));
        $this->assertSame(['Your contract is ending'], $titles($this->worker));

        $this->travelTo('2026-03-25 09:00:00');
        $this->artisan('hr:expiry-alerts')->expectsOutputToContain('Warnings sent: 1');
    }

    public function test_settings_and_delivery_results_are_restricted(): void
    {
        $this->actingAs($this->worker)->getJson('/api/v1/system-settings')->assertForbidden();
        $this->getJson('/api/v1/notification-deliveries')->assertForbidden();

        $this->actingAs($this->hr)->putJson('/api/v1/system-settings', ['expiry_alert_days' => [14, 60]])
            ->assertOk()->assertJsonPath('data.expiry_alert_days', [60, 14]);
        $this->putJson('/api/v1/system-settings', ['expiry_alert_days' => []])->assertStatus(422);

        $this->worker->notify($n = new AppNotification('requests', 't', 'b', '/'));
        NotificationDelivery::create([
            'notification_id' => '00000000-0000-0000-0000-000000000001', 'user_id' => $this->worker->id,
            'channel' => 'mail', 'status' => 'failed', 'error' => 'Refused',
        ]);
        $this->getJson('/api/v1/notification-deliveries?status=failed')
            ->assertJsonPath('data.0.recipient', $this->worker->email)->assertJsonPath('data.0.error', 'Refused');
    }
}
