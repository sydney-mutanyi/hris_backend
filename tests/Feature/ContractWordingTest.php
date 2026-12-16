<?php

namespace Tests\Feature;

use App\Enums\PermissionName;
use App\Enums\RoleName;
use App\Models\Contract;
use App\Models\ContractTemplate;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Role;
use App\Models\SystemSetting;
use App\Models\User;
use Database\Seeders\ContractTemplateSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** Contract templates and the wording prepared from them. Today is 2 March 2026. */
class ContractWordingTest extends TestCase
{
    private const BODY = "# Contract\n\n{{employer_name}} employs **{{employee_name}}**, ID {{national_id}}, "
        ."PIN {{ kra_pin }}.\n\n1. From {{start_date}} to {{end_date}}.\n2. Notice: {{notice_period}}.\n3. Pay: {{salary}}.";

    private User $hr;

    private User $secondHr;

    private User $officer;

    private User $headUser;

    private User $workerUser;

    private Employee $worker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-03-02 09:00:00');
        // Most tests here follow two HR people; approving alone is tested on its own.
        Role::findByName(RoleName::HrAdministrator->value, 'web')->revokePermissionTo(PermissionName::ContractsApproveAlone->value);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->hr = $this->userWithRole(RoleName::HrAdministrator);
        $this->secondHr = $this->userWithRole(RoleName::HrAdministrator);
        $this->officer = $this->userWithRole(RoleName::HrOfficer);
        $department = Department::factory()->create();
        $this->headUser = $this->userWithRole(RoleName::DepartmentHead);
        $head = Employee::factory()->create(['user_id' => $this->headUser->id, 'department_id' => $department->id]);
        $department->update(['head_employee_id' => $head->id]);
        $this->workerUser = $this->userWithRole(RoleName::Employee);
        $this->worker = Employee::factory()->create([
            'user_id' => $this->workerUser->id, 'department_id' => $department->id,
            'first_name' => 'Amina', 'last_name' => 'Otieno',
        ]);
    }

    private function template(string $body = self::BODY, array $extra = []): int
    {
        return $this->actingAs($this->officer)->postJson('/api/v1/contract-templates', [
            'name' => 'Fixed term', 'contract_type' => 'contract', 'body' => $body, ...$extra,
        ])->assertCreated()->json('data.id');
    }

    private function approved(string $body = self::BODY): int
    {
        $id = $this->template($body);
        $this->postJson("/api/v1/contract-templates/{$id}/submission")->assertOk();
        $this->approveTemplate($this->hr, $id)->assertOk();

        return $id;
    }

    private function templateMark(User $user, int $id): ?string
    {
        return $this->actingAs($user)->getJson("/api/v1/contract-templates/{$id}")->json('data.fingerprint');
    }

    private function approveTemplate(User $user, int $id, array $extra = [])
    {
        return $this->actingAs($user)->postJson("/api/v1/contract-templates/{$id}/approval",
            ['fingerprint' => $this->templateMark($user, $id), ...$extra]);
    }

    private function wordingMark(User $user, int $contract): ?string
    {
        return $this->actingAs($user)->getJson("/api/v1/contracts/{$contract}/wording")->json('data.fingerprint');
    }

    /** The second HR person approves what was typed in, then the preparer issues. */
    private function approveAndIssue(int $contract)
    {
        $this->wording($this->secondHr, $contract, 'approval',
            ['fingerprint' => $this->wordingMark($this->secondHr, $contract)])->assertOk();

        return $this->wording($this->hr, $contract, 'issue');
    }

    private function draft(array $extra = []): int
    {
        return $this->actingAs($this->hr)->postJson("/api/v1/employees/{$this->worker->id}/contracts", [
            'contract_type' => 'contract', 'start_date' => '2026-04-01', 'end_date' => '2027-03-31',
            'notice_period_days' => 30, ...$extra,
        ])->assertCreated()->json('data.id');
    }

    private function completeRecords(): void
    {
        $this->actingAs($this->hr)->putJson('/api/v1/system-settings/employer', [
            'legal_name' => 'Example Works Limited', 'signatory_name' => 'J. Mwangi', 'signatory_title' => 'HR Director',
        ])->assertOk();
        $this->worker->forceFill(['national_id_number' => '12345678', 'kra_pin' => 'A123456789Z'])->save();
    }

    private function prepare(int $contract, int $template, array $extra = [])
    {
        return $this->actingAs($this->hr)->putJson("/api/v1/contracts/{$contract}/wording", [
            'template_id' => $template, 'salary' => 'KES 90,000 per month', ...$extra,
        ]);
    }

    private function wording(User $user, int $contract, string $action, array $body = [])
    {
        return $this->actingAs($user)->postJson("/api/v1/contracts/{$contract}/wording/{$action}", $body);
    }

    public function test_wording_is_approved_by_someone_who_did_not_write_it(): void
    {
        $this->actingAs($this->hr)->postJson('/api/v1/contract-templates', ['name' => 'Mine', 'body' => 'Hello {{employee_name}}'])
            ->assertCreated();
        $id = ContractTemplate::firstOrFail()->id;
        $this->postJson("/api/v1/contract-templates/{$id}/submission")->assertOk()
            ->assertJsonPath('data.abilities.approve', false)->assertJsonPath('data.wrote_latest', true);
        $this->approveTemplate($this->hr, $id)->assertStatus(422)->assertJsonValidationErrors('template');

        // Editing before sending in also bars a person from approving.
        $this->actingAs($this->officer)->postJson("/api/v1/contract-templates/{$id}/approval")->assertForbidden();
        $this->actingAs($this->secondHr)->postJson("/api/v1/contract-templates/{$id}/return", [])
            ->assertStatus(422)->assertJsonValidationErrors('comment');
        $this->approveTemplate($this->secondHr, $id, ['note' => 'Checked by counsel'])
            ->assertOk()->assertJsonPath('data.approved_version', 1);
    }

    public function test_only_the_wording_that_was_read_can_be_approved(): void
    {
        $id = $this->template();
        $this->postJson("/api/v1/contract-templates/{$id}/submission")->assertOk();
        $read = $this->templateMark($this->hr, $id);

        $this->postJson("/api/v1/contract-templates/{$id}/return", ['comment' => 'Again'])->assertOk();
        $this->actingAs($this->officer)->putJson("/api/v1/contract-templates/{$id}",
            ['name' => 'Fixed term', 'contract_type' => 'contract', 'body' => 'Changed'])->assertOk();
        $this->postJson("/api/v1/contract-templates/{$id}/submission")->assertOk();

        $this->actingAs($this->hr)->postJson("/api/v1/contract-templates/{$id}/approval", ['fingerprint' => $read])
            ->assertStatus(422)->assertJsonValidationErrors('template');
        $this->approveTemplate($this->hr, $id)->assertOk();

        // The same holds for what is typed in for one person.
        $contract = $this->draft();
        $this->completeRecords();
        $this->prepare($contract, $id, ['salary' => null, 'additional_terms' => 'A car.'])->assertOk();
        $read = $this->wordingMark($this->secondHr, $contract);
        $this->actingAs($this->hr)->putJson("/api/v1/contracts/{$contract}", [
            'contract_type' => 'contract', 'start_date' => '2026-05-01', 'end_date' => '2027-03-31', 'notice_period_days' => 30,
        ])->assertOk();
        $this->actingAs($this->secondHr)->postJson("/api/v1/contracts/{$contract}/wording/approval", ['fingerprint' => $read])
            ->assertOk();
    }

    public function test_a_change_after_approval_needs_a_new_approval(): void
    {
        $template = $this->approved();
        $contract = $this->draft();
        $this->completeRecords();
        $this->prepare($contract, $template)->assertOk()->assertJsonPath('data.wording.status', 'awaiting_approval');
        $this->wording($this->hr, $contract, 'issue')->assertStatus(422);
        $this->wording($this->secondHr, $contract, 'approval',
            ['fingerprint' => $this->wordingMark($this->secondHr, $contract)])->assertOk();

        $this->worker->forceFill(['last_name' => 'Wanjiru'])->save();
        $this->wording($this->hr, $contract, 'issue')->assertStatus(422)->assertJsonValidationErrors('wording');

        $this->prepare($contract, $template)->assertOk();
        $this->approveAndIssue($contract)->assertOk();
    }

    public function test_what_was_issued_is_kept_even_when_the_draft_is_dropped(): void
    {
        $template = $this->approved();
        $contract = $this->draft();
        $this->completeRecords();
        $this->prepare($contract, $template)->assertOk();
        $this->approveAndIssue($contract)->assertOk();
        $this->wording($this->hr, $contract, 'withdrawal')->assertOk()->assertJsonCount(1, 'data.copies');
        $this->wording($this->hr, $contract, 'issue')->assertOk()->assertJsonCount(2, 'data.copies');

        $this->deleteJson("/api/v1/contracts/{$contract}")->assertOk();

        $kept = Contract::findOrFail($contract);
        $this->assertSame('cancelled', $kept->status);
        $this->assertSame(0, DB::table('contract_wordings')->count());
        $this->assertSame(0, DB::table('contract_issued_copies')->whereNull('withdrawn_at')->count());

        $copy = $this->getJson("/api/v1/contracts/{$contract}/wording")->assertOk()
            ->assertJsonPath('data.wording', null)->json('data.copies.0.id');
        $this->actingAs($this->officer)->getJson("/api/v1/contracts/{$contract}/wording/copies/{$copy}")->assertOk()
            ->assertJsonPath('data.signature.employee_name', 'Amina Otieno');
        $this->assertStringContainsString('KES 90,000', $this->getJson("/api/v1/contracts/{$contract}/wording/copies/{$copy}")->json('data.content'));
        $this->actingAs($this->superAdmin())->getJson("/api/v1/contracts/{$contract}/wording/copies/{$copy}")->assertOk();

        foreach ([$this->workerUser, $this->headUser] as $user) {
            $this->actingAs($user)->getJson("/api/v1/contracts/{$contract}/wording/copies/{$copy}")->assertNotFound();
        }

        $this->actingAs($this->hr)->putJson("/api/v1/contracts/{$contract}", ['notes' => 'x'])->assertStatus(422);
    }

    public function test_issued_renewals_and_drafts_of_leavers_are_cancelled_not_deleted(): void
    {
        $template = $this->approved();
        $this->completeRecords();
        $current = $this->draft(['start_date' => '2025-04-01', 'end_date' => '2026-03-31']);
        $this->postJson("/api/v1/contracts/{$current}/activate")->assertOk();
        $renewal = $this->postJson("/api/v1/contracts/{$current}/decision", ['choice' => 'renew'])->json('data.renewal_id');
        $this->prepare($renewal, $template)->assertOk();
        $this->approveAndIssue($renewal)->assertOk();

        $this->postJson("/api/v1/contracts/{$current}/decision", ['choice' => 'do_not_renew', 'comment' => 'No budget'])->assertOk();
        $this->assertSame('cancelled', Contract::findOrFail($renewal)->status);

        // The earlier term is free to be renewed again.
        $second = $this->postJson("/api/v1/contracts/{$current}/decision", ['choice' => 'renew'])->assertOk()->json('data.renewal_id');
        $this->assertNotSame($renewal, $second);
        $this->prepare($second, $template)->assertOk();
        $this->approveAndIssue($second)->assertOk();

        $this->patchJson("/api/v1/employees/{$this->worker->id}/status", [
            'employment_status' => 'resigned', 'effective_on' => '2026-03-01', 'reason' => 'Left',
        ])->assertOk();
        $this->assertSame('cancelled', Contract::findOrFail($second)->status);
        $this->assertSame(2, DB::table('contract_issued_copies')->count());
    }

    public function test_an_issued_contract_keeps_its_logo(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('branding/old.png', 'OLD');
        SystemSetting::write('branding', ['logo_path' => 'branding/old.png']);
        $template = $this->approved();
        $contract = $this->draft();
        $this->completeRecords();
        $this->prepare($contract, $template)->assertOk();
        $this->approveAndIssue($contract)->assertOk();

        // As when a new logo is uploaded, the old file goes.
        Storage::disk('local')->delete('branding/old.png');
        Storage::disk('local')->put('branding/new.png', 'NEW');
        SystemSetting::write('branding', ['logo_path' => 'branding/new.png']);

        $logo = $this->actingAs($this->hr)->getJson("/api/v1/contracts/{$contract}/wording")->json('data.logo');
        $this->assertStringEndsWith(base64_encode('OLD'), $logo);
    }

    public function test_approved_wording_changes_only_through_a_new_approved_version(): void
    {
        $id = $this->approved();
        $edit = ['name' => 'Fixed term', 'contract_type' => 'contract', 'body' => 'New text'];

        $this->actingAs($this->officer)->putJson("/api/v1/contract-templates/{$id}", $edit)
            ->assertStatus(422)->assertJsonValidationErrors('body');
        $this->deleteJson("/api/v1/contract-templates/{$id}")->assertStatus(422);
        $this->postJson("/api/v1/contract-templates/{$id}/versions")->assertOk()->assertJsonPath('data.latest_version', 2);
        $this->putJson("/api/v1/contract-templates/{$id}", [...$edit, 'contract_type' => 'intern'])
            ->assertStatus(422)->assertJsonValidationErrors('contract_type');
        $this->putJson("/api/v1/contract-templates/{$id}", $edit)->assertOk()->assertJsonPath('data.approved_version', 1);
        $this->postJson("/api/v1/contract-templates/{$id}/submission");
        $this->approveTemplate($this->hr, $id)->assertOk()
            ->assertJsonPath('data.approved_version', 2)->assertJsonPath('data.versions.1.status', 'superseded');
    }

    public function test_unknown_fields_are_refused_and_the_seeded_template_is_approved(): void
    {
        foreach (['Pay {{wages}}', 'Name {{employee_name}', 'Name {{Employee Name}}'] as $body) {
            $this->actingAs($this->officer)->postJson('/api/v1/contract-templates', ['name' => 'Bad', 'body' => $body])
                ->assertStatus(422)->assertJsonValidationErrors('body');
        }

        $this->seed(ContractTemplateSeeder::class);
        $seeded = ContractTemplate::firstOrFail();
        $this->assertSame('Fixed term contract', $seeded->name);
        $this->assertSame('approved', $seeded->versions()->firstOrFail()->status);
        $this->assertStringNotContainsString('SAMPLE', $seeded->versions()->firstOrFail()->body);
    }

    public function test_nothing_is_issued_with_a_blank_and_issued_text_is_kept(): void
    {
        $template = $this->approved();
        $contract = $this->draft();
        $this->prepare($contract, $template)->assertOk();

        $problems = $this->approveAndIssue($contract)->assertStatus(422)->json('errors.wording');
        $this->assertStringContainsString('National ID or passport number is missing', implode(' ', $problems));
        $this->assertStringContainsString('Signatory name is missing', implode(' ', $problems));

        $this->completeRecords();
        $this->prepare($contract, $template)->assertOk();
        $content = $this->approveAndIssue($contract)->assertOk()
            ->assertJsonPath('data.signature.signatory_name', 'J. Mwangi')->json('data.content');

        foreach (['Example Works Limited', '**Amina Otieno**', 'ID 12345678', 'PIN A123456789Z',
            'From 1 April 2026 to 31 March 2027', 'Notice: 30 days', 'KES 90,000 per month'] as $expected) {
            $this->assertStringContainsString($expected, $content);
        }

        $this->worker->forceFill(['last_name' => 'Changed'])->save();
        $this->getJson("/api/v1/contracts/{$contract}/wording")->assertJsonPath('data.content', $content);

        // Pay and identity numbers are not readable in the database itself.
        $row = json_encode([DB::table('contract_wordings')->first(), DB::table('employees')->find($this->worker->id)]);

        foreach (['12345678', 'A123456789Z', '90,000'] as $secret) {
            $this->assertStringNotContainsString($secret, $row);
        }
    }

    public function test_only_hr_with_document_access_and_the_person_once_issued_see_the_wording(): void
    {
        $template = $this->approved();
        $contract = $this->draft();
        $this->completeRecords();
        $this->prepare($contract, $template)->assertOk();
        $url = "/api/v1/contracts/{$contract}/wording";

        $this->actingAs($this->workerUser)->getJson("/api/v1/contracts/{$contract}")->assertNotFound();
        $this->getJson($url)->assertNotFound();

        $this->approveAndIssue($contract)->assertOk();

        $this->actingAs($this->workerUser)->getJson("/api/v1/contracts/{$contract}")->assertOk()
            ->assertJsonPath('data.wording.status', 'issued')->assertJsonPath('data.abilities.edit', false)
            ->assertJsonMissingPath('data.notes')->assertJsonMissingPath('data.history');
        $this->getJson($url)->assertOk()->assertJsonMissingPath('data.wording.salary')
            ->assertJsonMissingPath('data.wording.prepared_by')->assertJsonPath('data.abilities.withdraw', false);
        $this->wording($this->workerUser, $contract, 'withdrawal')->assertForbidden();
        $this->assertSame('Contract ready to read', $this->workerUser->notifications()->first()->data['title']);

        // A department head never sees a draft.
        $this->actingAs($this->headUser)->getJson($url)->assertNotFound();

        $this->actingAs($this->officer)->getJson($url)->assertOk();
        $this->wording($this->officer, $contract, 'withdrawal')->assertForbidden();
        $this->assertDatabaseHas('audit_logs', ['action' => 'contract.wording_viewed', 'user_id' => $this->officer->id]);

        $this->wording($this->hr, $contract, 'withdrawal')->assertOk();
        $this->actingAs($this->workerUser)->getJson($url)->assertNotFound();
    }

    public function test_the_head_sees_a_signed_contract_but_not_its_wording(): void
    {
        $template = $this->approved();
        $contract = $this->draft(['start_date' => '2026-03-01']);
        $this->completeRecords();
        $this->prepare($contract, $template)->assertOk();
        $this->approveAndIssue($contract)->assertOk();
        $this->postJson("/api/v1/contracts/{$contract}/activate")->assertOk();

        $this->actingAs($this->headUser)->getJson("/api/v1/contracts/{$contract}")->assertOk()
            ->assertJsonPath('data.wording', null);
        $this->getJson("/api/v1/contracts/{$contract}/wording")->assertForbidden();
        $this->actingAs($this->workerUser)->getJson("/api/v1/contracts/{$contract}/wording")->assertOk();
    }

    public function test_additional_terms_need_a_second_person(): void
    {
        $template = $this->approved();
        $contract = $this->draft();
        $this->completeRecords();
        $this->prepare($contract, $template, ['additional_terms' => 'Uses {{salary}}'])
            ->assertStatus(422)->assertJsonValidationErrors('additional_terms');
        $this->prepare($contract, $template, ['additional_terms' => 'A car is provided.'])->assertOk()
            ->assertJsonPath('data.wording.status', 'awaiting_approval')->assertJsonPath('data.abilities.approve', false);

        $this->wording($this->hr, $contract, 'issue')->assertStatus(422);
        $this->wording($this->hr, $contract, 'approval', ['fingerprint' => str_repeat('a', 64)])->assertStatus(422);
        $this->wording($this->officer, $contract, 'approval')->assertForbidden();
        $this->wording($this->secondHr, $contract, 'return', ['comment' => 'Say which car'])->assertOk();
        $this->wording($this->hr, $contract, 'issue')->assertStatus(422);

        $this->prepare($contract, $template, ['additional_terms' => 'A pool car is provided.']);
        $content = $this->approveAndIssue($contract)->assertOk()->json('data.content');
        $this->assertStringEndsWith("## Additional terms\n\nA pool car is provided.", $content);

        // Changing anything afterwards starts the approval again.
        $this->wording($this->hr, $contract, 'withdrawal')->assertOk()->assertJsonPath('data.wording.status', 'approved');
        $this->prepare($contract, $template, ['additional_terms' => 'Two cars.'])
            ->assertJsonPath('data.wording.status', 'awaiting_approval');
    }

    public function test_quoted_terms_are_held_while_issued_and_signed_wording_is_final(): void
    {
        $template = $this->approved();
        $contract = $this->draft(['start_date' => '2026-03-01']);
        $this->completeRecords();
        $this->prepare($contract, $template)->assertOk();
        $this->postJson("/api/v1/contracts/{$contract}/activate")->assertStatus(422)->assertJsonValidationErrors('contract');
        $this->approveAndIssue($contract)->assertOk();

        $terms = ['contract_type' => 'contract', 'start_date' => '2026-03-01', 'end_date' => '2028-01-01', 'notice_period_days' => 30];
        $this->putJson("/api/v1/contracts/{$contract}", $terms)->assertStatus(422)->assertJsonValidationErrors('end_date');
        $this->putJson("/api/v1/contracts/{$contract}", [...$terms, 'end_date' => '2027-03-31', 'notes' => 'Sent'])->assertOk();
        $this->prepare($contract, $template)->assertStatus(422);

        $this->postJson("/api/v1/contracts/{$contract}/activate")->assertOk();
        $this->wording($this->hr, $contract, 'withdrawal')->assertStatus(422);
        $this->putJson("/api/v1/contracts/{$contract}", ['notice_period_days' => 60])
            ->assertStatus(422)->assertJsonValidationErrors('notice_period_days');
    }

    public function test_only_suitable_approved_templates_are_used_and_renewals_suggest_the_last_one(): void
    {
        $unapproved = $this->template(extra: ['name' => 'Unapproved']);
        $contract = $this->draft(['start_date' => '2026-03-01', 'end_date' => '2026-03-31']);
        $this->completeRecords();
        $this->prepare($contract, $unapproved)->assertStatus(422)->assertJsonValidationErrors('template_id');

        $template = $this->approved();
        $this->actingAs($this->hr)->getJson("/api/v1/contracts/{$contract}/wording/options")->assertOk()
            ->assertJsonCount(1, 'data.templates')->assertJsonPath('data.templates.0.uses_salary', true);
        $this->prepare($contract, $template)->assertOk();
        $this->approveAndIssue($contract)->assertOk();
        $this->postJson("/api/v1/contracts/{$contract}/activate")->assertOk();
        $renewal =$this->postJson("/api/v1/contracts/{$contract}/decision", ['choice' => 'renew'])->json('data.renewal_id');
        $this->getJson("/api/v1/contracts/{$renewal}/wording/options")->assertJsonPath('data.suggested_template_id', $template);

        // A retired template cannot be issued, even if already chosen.
        $this->prepare($renewal, $template)->assertOk();
        $this->patchJson("/api/v1/contract-templates/{$template}/retirement", ['retired' => true])->assertOk();
        $this->wording($this->hr, $renewal, 'issue')->assertStatus(422);
        $this->prepare($renewal, $template)->assertStatus(422);

        // Removing the draft contract takes its unfinished wording with it.
        $this->deleteJson("/api/v1/contracts/{$renewal}")->assertOk();
        $this->assertSame(1, DB::table('contract_wordings')->count());
        $this->assertSame(1, Contract::count());
    }

    public function test_hr_can_edit_the_template_text_for_one_contract_with_a_second_approval(): void
    {
        $this->completeRecords();
        $template = $this->approved("# Contract\n\nHello {{employee_name}}.");
        $contract = $this->draft();
        $options = $this->actingAs($this->hr)->getJson("/api/v1/contracts/{$contract}/wording/options")->assertOk();
        $this->assertSame("# Contract\n\nHello {{employee_name}}.", $options->json('data.templates.0.body'));
        $this->assertNotEmpty($options->json('data.fields'));

        // The template's own text, however its lines end, is not an edit and needs no second approval.
        $this->prepare($contract, $template, ['salary' => null, 'body' => "# Contract\r\n\r\nHello {{employee_name}}.  \r\n"])
            ->assertOk()->assertJsonPath('data.wording.edited', false)->assertJsonPath('data.wording.status', 'preparing');

        foreach (['Pay {{wages}}'] as $bad) {
            $this->prepare($contract, $template, ['salary' => null, 'body' => $bad])
                ->assertStatus(422)->assertJsonValidationErrors('body');
        }

        $this->prepare($contract, $template, ['salary' => 'KES 1', 'body' => 'No pay field here'])
            ->assertStatus(422)->assertJsonValidationErrors('salary');

        $this->prepare($contract, $template, ['salary' => null, 'body' => "# Renewal\n\nWelcome back {{employee_name}}."])
            ->assertOk()->assertJsonPath('data.wording.edited', true)
            ->assertJsonPath('data.wording.status', 'awaiting_approval')
            ->assertJsonPath('data.content', "# Renewal\n\nWelcome back Amina Otieno.");
        $this->wording($this->hr, $contract, 'issue')->assertStatus(422);

        $this->approveAndIssue($contract)->assertOk()->assertJsonPath('data.wording.status', 'issued')
            ->assertJsonPath('data.content', "# Renewal\n\nWelcome back Amina Otieno.");
        $this->assertStringNotContainsString('Welcome back', (string) DB::table('contract_wordings')->value('body'));
    }

    public function test_the_system_administrator_approves_their_own_template_but_not_their_own_contract(): void
    {
        $boss = $this->superAdmin();
        $this->completeRecords();
        $id = $this->actingAs($boss)->postJson('/api/v1/contract-templates', ['name' => 'Mine', 'body' => self::BODY])
            ->assertCreated()->assertJsonPath('data.abilities.approve', true)
            ->assertJsonPath('data.abilities.approves_alone', true)->json('data.id');
        $this->approveTemplate($boss, $id)->assertOk()->assertJsonPath('data.approved_version', 1);

        // A contract of their own is still handled by someone else.
        $this->worker->forceFill(['user_id' => $boss->id])->save();
        $this->actingAs($boss->fresh())->postJson("/api/v1/employees/{$this->worker->id}/contracts", [
            'contract_type' => 'contract', 'start_date' => '2026-03-01', 'end_date' => '2027-02-28', 'notice_period_days' => 30,
        ])->assertForbidden();
    }

    public function test_an_hr_administrator_writes_approves_and_issues_alone(): void
    {
        Role::findByName(RoleName::HrAdministrator->value, 'web')->givePermissionTo(PermissionName::ContractsApproveAlone->value);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->completeRecords();

        // A template goes from draft to approved in one step, with the same checks as sending it.
        $id = $this->actingAs($this->hr)->postJson('/api/v1/contract-templates', [
            'name' => 'Solo', 'contract_type' => 'contract', 'body' => self::BODY,
        ])->assertCreated()->assertJsonPath('data.abilities.approve', true)->json('data.id');
        $this->approveTemplate($this->hr, $id)->assertOk()->assertJsonPath('data.versions.0.status', 'approved')
            ->assertJsonPath('data.versions.0.approved_by', $this->hr->name);

        // The contract they prepared is approved by them on the record, then issued.
        $contract = $this->draft();
        $this->prepare($contract, $id, ['body' => self::BODY."\n4. Edited."])->assertOk()
            ->assertJsonPath('data.wording.status', 'awaiting_approval')
            ->assertJsonPath('data.abilities.approve', true)->assertJsonPath('data.abilities.approve_and_issue', true)
            ->assertJsonPath('data.abilities.return', false)->assertJsonPath('data.abilities.issue', false);
        $this->wording($this->hr, $contract, 'issue')->assertStatus(422);
        $this->wording($this->hr, $contract, 'approval', ['fingerprint' => $this->wordingMark($this->hr, $contract)])
            ->assertOk()->assertJsonPath('data.wording.approved_by', $this->hr->name);
        $this->wording($this->hr, $contract, 'issue')->assertOk()->assertJsonPath('data.wording.status', 'issued');
        $this->assertNull(DB::table('contract_events')->where('event', 'wording_issued')->value('comment'));
    }

    public function test_contracts_download_as_pdf_for_hr_and_once_issued_for_the_person(): void
    {
        $this->completeRecords();
        $template = $this->approved();
        $contract = $this->draft();
        $url = "/api/v1/contracts/{$contract}/wording/pdf";
        $this->actingAs($this->hr)->get($url)->assertNotFound();
        $this->prepare($contract, $template)->assertOk();

        $draft = $this->actingAs($this->hr)->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $draft->getContent());
        $this->assertStringContainsString('DRAFT Contract', $draft->headers->get('Content-Disposition'));
        $this->actingAs($this->workerUser)->get($url)->assertNotFound();

        $this->approveAndIssue($contract)->assertOk();
        $issued = $this->actingAs($this->workerUser)->get($url)->assertOk();
        $this->assertStringStartsWith('%PDF', $issued->getContent());
        $this->assertStringNotContainsString('DRAFT', $issued->headers->get('Content-Disposition'));

        $copy = $this->actingAs($this->hr)->getJson("/api/v1/contracts/{$contract}/wording")->json('data.copies.0.id');
        $this->get("/api/v1/contracts/{$contract}/wording/copies/{$copy}/pdf")->assertOk();
        $this->actingAs($this->workerUser)->get("/api/v1/contracts/{$contract}/wording/copies/{$copy}/pdf")->assertForbidden();
        // Not yet signed, so the head cannot even see the contract.
        $this->actingAs($this->headUser)->get($url)->assertNotFound();
    }

    public function test_nobody_prepares_their_own_contract_wording(): void
    {
        $template = $this->approved();
        $contract = $this->draft();
        $this->worker->forceFill(['user_id' => $this->secondHr->id])->save();

        $this->actingAs($this->secondHr->fresh())->putJson("/api/v1/contracts/{$contract}/wording", ['template_id' => $template])
            ->assertForbidden();
    }

    public function test_identity_numbers_are_checked_and_private(): void
    {
        $e = $this->worker;
        $record = [
            'employee_number' => $e->employee_number, 'first_name' => 'Amina', 'last_name' => 'Otieno',
            'employment_type' => 'permanent', 'probation_status' => 'not_applicable',
            'department_id' => $e->department_id, 'designation_id' => $e->designation_id, 'joined_on' => '2025-01-06',
        ];

        $this->actingAs($this->hr)->putJson("/api/v1/employees/{$e->id}", [...$record, 'kra_pin' => 'A12#45'])
            ->assertStatus(422)->assertJsonValidationErrors('kra_pin');
        $this->putJson("/api/v1/employees/{$e->id}", [...$record, 'kra_pin' => ' a123456789z ', 'national_id_number' => '12345678'])
            ->assertOk()->assertJsonPath('data.personal.kra_pin', 'A123456789Z');
        $this->actingAs($this->headUser)->getJson("/api/v1/employees/{$e->id}")->assertOk()
            ->assertJsonMissingPath('data.personal');
        $this->assertStringNotContainsString('12345678', DB::table('audit_logs')->get()->toJson());

        $this->actingAs($this->officer)->getJson('/api/v1/system-settings/employer')->assertForbidden();
        $this->actingAs($this->workerUser)->getJson('/api/v1/contract-templates')->assertForbidden();
    }
}
