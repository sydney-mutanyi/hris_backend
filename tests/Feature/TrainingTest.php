<?php

namespace Tests\Feature;

use App\Enums\RoleName;
use App\Models\Employee;
use App\Models\TrainingRecord;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class TrainingTest extends TestCase
{
    private User $hr;

    private User $workerUser;

    private Employee $worker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-03-02 09:00:00');
        Storage::fake('local');
        $this->hr = $this->userWithRole(RoleName::HrOfficer);
        [$this->workerUser, $this->worker] = $this->staff(RoleName::Employee);
    }

    /** @return array{0: User, 1: Employee} */
    private function staff(RoleName $role): array
    {
        $user = $this->userWithRole($role);

        return [$user, Employee::factory()->create(['user_id' => $user->id])];
    }

    private function pdf(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('certificate.pdf', '%PDF-1.4');
    }

    private function record(User $as, array $extra = [])
    {
        return $this->actingAs($as)->post('/api/v1/training-records', [
            'title' => 'First aid', 'provider' => 'Red Cross', 'kind' => 'certification',
            'completed_on' => '2026-01-10', 'expires_on' => '2027-01-10', ...$extra,
        ], ['Accept' => 'application/json']);
    }

    public function test_hr_records_verified_training_with_a_certificate(): void
    {
        $id = $this->record($this->hr, ['employee_id' => $this->worker->id, 'certificate' => $this->pdf()])
            ->assertCreated()
            ->assertJsonPath('data.status', 'verified')
            ->assertJsonPath('data.employee.id', $this->worker->id)
            ->assertJsonPath('data.certificate_name', 'certificate.pdf')
            ->json('data.id');

        $this->actingAs($this->workerUser)->get("/api/v1/training-records/{$id}/certificate")->assertOk();
        $this->assertDatabaseHas('audit_logs', ['action' => 'training.certificate_downloaded']);
        $this->actingAs($this->workerUser)->getJson('/api/v1/training-records')->assertOk()
            ->assertJsonPath('data.0.abilities.edit', false);
    }

    public function test_an_employee_sends_training_that_hr_verifies(): void
    {
        $id = $this->record($this->workerUser)->assertCreated()
            ->assertJsonPath('data.status', 'pending')->json('data.id');
        $this->assertSame(1, $this->hr->notifications()->count());

        // Still theirs to change while it waits.
        $this->actingAs($this->workerUser)->postJson("/api/v1/training-records/{$id}", [
            'title' => 'First aid level 2', 'kind' => 'certification',
        ])->assertOk();
        $this->actingAs($this->workerUser)->postJson("/api/v1/training-records/{$id}/verify")->assertForbidden();

        $this->actingAs($this->hr)->postJson("/api/v1/training-records/{$id}/verify")->assertOk()
            ->assertJsonPath('data.status', 'verified');
        $this->assertContains('Training record verified',
            $this->workerUser->notifications()->get()->pluck('data.title')->all());

        // Verified: only HR changes or removes it.
        $this->actingAs($this->workerUser)->postJson("/api/v1/training-records/{$id}", [
            'title' => 'Changed', 'kind' => 'course',
        ])->assertStatus(422);
        $this->actingAs($this->workerUser)->deleteJson("/api/v1/training-records/{$id}")->assertStatus(422);
        $this->actingAs($this->hr)->deleteJson("/api/v1/training-records/{$id}")->assertOk();
        $this->assertSoftDeleted('training_records', ['id' => $id]);
    }

    public function test_rejection_needs_a_reason_and_a_change_sends_it_back(): void
    {
        $id = $this->record($this->workerUser)->json('data.id');

        $this->actingAs($this->hr)->postJson("/api/v1/training-records/{$id}/reject")->assertStatus(422);
        $this->actingAs($this->hr)->postJson("/api/v1/training-records/{$id}/reject", ['note' => 'Certificate unreadable'])
            ->assertOk()->assertJsonPath('data.status', 'rejected')->assertJsonPath('data.review_note', 'Certificate unreadable');

        $this->actingAs($this->workerUser)->post("/api/v1/training-records/{$id}", [
            'title' => 'First aid', 'kind' => 'certification', 'certificate' => $this->pdf(),
        ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.status', 'pending');
    }

    public function test_nobody_verifies_their_own_training(): void
    {
        [$hrWithRecord] = $this->staff(RoleName::HrOfficer);

        $id = $this->record($hrWithRecord)->assertCreated()->assertJsonPath('data.status', 'pending')->json('data.id');
        $this->actingAs($hrWithRecord)->postJson("/api/v1/training-records/{$id}/verify")->assertForbidden();
        $this->actingAs($this->hr)->postJson("/api/v1/training-records/{$id}/verify")->assertOk();
    }

    public function test_employees_see_and_add_only_their_own(): void
    {
        [$otherUser, $other] = $this->staff(RoleName::Employee);
        $theirs = $this->record($this->hr, ['employee_id' => $other->id])->json('data.id');

        $this->record($this->workerUser, ['employee_id' => $other->id])->assertForbidden();
        $this->actingAs($this->workerUser)->getJson('/api/v1/training-records')->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($this->workerUser)->getJson("/api/v1/training-records/{$theirs}/certificate")->assertNotFound();
        $this->actingAs($this->workerUser)->postJson("/api/v1/training-records/{$theirs}", [
            'title' => 'x', 'kind' => 'course',
        ])->assertNotFound();
        $this->actingAs($otherUser)->getJson('/api/v1/training-records')->assertJsonCount(1, 'data');
    }

    public function test_expiring_certificates_are_listed_and_warned_about_once(): void
    {
        $this->record($this->hr, ['employee_id' => $this->worker->id, 'expires_on' => '2026-03-09'])->assertCreated();
        $this->record($this->hr, ['employee_id' => $this->worker->id, 'title' => 'Forklift', 'expires_on' => '2026-02-01'])->assertCreated();

        $this->actingAs($this->hr)->getJson('/api/v1/training-records?expiring_within=30')->assertJsonCount(1, 'data');
        $this->actingAs($this->hr)->getJson('/api/v1/training-records?expiring_within=0')
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.expired', true);

        $this->artisan('hr:expiry-alerts')->assertSuccessful();
        $this->artisan('hr:expiry-alerts')->assertSuccessful();
        $this->assertSame(1, DB::table('expiry_alerts')->where('subject_type', 'training')->count());
        $this->assertDatabaseHas('expiry_alerts', ['subject_type' => 'training']);
        $this->assertContains('Your certificate is expiring',
            $this->workerUser->notifications()->get()->pluck('data.title')->all());
    }

    public function test_a_renewed_certificate_silences_the_old_one(): void
    {
        $this->record($this->hr, ['employee_id' => $this->worker->id, 'expires_on' => '2026-03-09'])->assertCreated();
        $this->record($this->hr, ['employee_id' => $this->worker->id, 'expires_on' => '2028-03-09'])->assertCreated();

        $this->artisan('hr:expiry-alerts')->assertSuccessful();
        $this->assertSame(0, DB::table('expiry_alerts')->where('subject_type', 'training')->count());
        $this->assertSame(2, TrainingRecord::count());
    }
}
