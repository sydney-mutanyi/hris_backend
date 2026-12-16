<?php

namespace Tests\Feature;

use App\Enums\RoleName;
use App\Models\AuditLog;
use App\Notifications\InvitationNotification;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class BrandingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function values(array $extra = []): array
    {
        return [
            'name' => 'Acme Limited', 'tagline' => 'Built well',
            'primary_color' => '#123456', 'accent_color' => '#F28316', ...$extra,
        ];
    }

    /** A real one-pixel image; the test server cannot draw its own. */
    private function png(string $name): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==',
        ));
    }

    private function save(array $extra = [])
    {
        return $this->postJson('/api/v1/system-settings/branding', $this->values($extra));
    }

    public function test_anyone_can_read_the_branding_before_signing_in(): void
    {
        $this->getJson('/api/v1/branding')->assertOk()->assertJsonPath('data', [
            'name' => 'Pavicon Kenya Limited', 'tagline' => 'New age of Technology',
            'primary_color' => '#3C3489', 'accent_color' => '#F28316', 'interface_style' => 'compact', 'logo_url' => null,
        ]);
        $this->getJson('/api/v1/branding/logo')->assertNotFound();
    }

    public function test_only_those_who_manage_settings_may_change_it(): void
    {
        $this->actingAs($this->userWithRole(RoleName::Employee));
        $this->save()->assertForbidden();

        $this->actingAs($this->superAdmin());
        $this->save()->assertOk()->assertJsonPath('data.name', 'Acme Limited');
        $this->getJson('/api/v1/auth/me')->assertJsonPath('data.organisation.name', 'Acme Limited');
        $this->assertTrue(AuditLog::where('action', 'branding.saved')->exists());
    }

    public function test_a_logo_can_be_replaced_and_removed(): void
    {
        $this->actingAs($this->userWithRole(RoleName::HrAdministrator));

        $this->save(['logo' => $this->png('one.png')])->assertOk();
        [$first] = Storage::disk('local')->files('branding');
        $url = $this->getJson('/api/v1/branding')->json('data.logo_url');
        $this->assertStringStartsWith('/api/v1/branding/logo?v=', $url);
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/png')
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        // Saving other fields keeps the logo.
        $this->save(['name' => 'Acme'])->assertJsonPath('data.logo_url', $url);

        $this->save(['logo' => $this->png('two.png')])->assertOk();
        Storage::disk('local')->assertMissing($first);
        $this->assertCount(1, Storage::disk('local')->files('branding'));

        $this->save(['remove_logo' => true])->assertJsonPath('data.logo_url', null);
        $this->assertCount(0, Storage::disk('local')->files('branding'));
    }

    public function test_unsafe_or_unreadable_choices_are_refused(): void
    {
        $this->actingAs($this->superAdmin());

        $svg = UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>');
        $this->save(['logo' => $svg])->assertJsonValidationErrors('logo');
        $this->save(['logo' => UploadedFile::fake()->createWithContent('logo.png', '<script></script>')])
            ->assertJsonValidationErrors('logo');
        $this->save(['primary_color' => '#FFE08A'])->assertJsonValidationErrors('primary_color');
        $this->save(['accent_color' => 'red; }'])->assertJsonValidationErrors('accent_color');
        $this->save(['name' => ''])->assertJsonValidationErrors('name');
    }

    public function test_the_default_style_is_one_of_two_and_survives_other_saves(): void
    {
        $this->actingAs($this->superAdmin());

        $this->save(['interface_style' => 'standard'])->assertJsonPath('data.interface_style', 'standard');
        $this->save()->assertJsonPath('data.interface_style', 'standard');
        $this->save(['interface_style' => 'neon'])->assertJsonValidationErrors('interface_style');
    }

    public function test_email_carries_the_chosen_name(): void
    {
        $user = $this->superAdmin();
        $this->actingAs($user);
        $this->save()->assertOk();

        $invitation = new InvitationNotification('token');
        event(new NotificationSending($user, $invitation, 'mail'));

        $this->assertSame('Your Acme Limited account', $invitation->toMail($user)->subject);
    }
}
