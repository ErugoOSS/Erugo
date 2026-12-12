<?php

namespace Tests\Feature;

use App\Mail\reverseShareInviteMail;
use App\Models\ReverseShareInvite;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

/**
 * A versioned template (reverseShareInviteMailV2) is sent by a mail that
 * reads its subject without the suffix. The editor has to save and show the
 * subject under that same key, or the admin's edit never goes out.
 */
class EmailTemplateSubjectTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private bool $hadTemplatesDir;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed();

        $this->hadTemplatesDir = is_dir(storage_path('templates'));

        $this->admin = User::createAccount([
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => 'password',
        ], ['active' => true, 'admin' => true]);
    }

    protected function tearDown(): void
    {
        File::delete(storage_path('templates/emails/reverseShareInviteMailV2.twig'));
        if (!$this->hadTemplatesDir) {
            File::deleteDirectory(storage_path('templates'));
        }
        parent::tearDown();
    }

    private function headers(): array
    {
        return ['Authorization' => 'Bearer ' . JWTAuth::fromUser($this->admin)];
    }

    private function inviteSubject(): string
    {
        $invite = (new ReverseShareInvite())->forceFill(['recipient_name' => 'Bob Smith']);

        return (new reverseShareInviteMail($this->admin, $invite, 'token'))->envelope()->subject;
    }

    public function test_a_saved_subject_for_a_versioned_template_is_the_one_sent(): void
    {
        $this->putJson('/api/email-templates', [[
            'id' => 'reverseShareInviteMailV2',
            'subject' => 'Please send us your files',
            'content' => 'Hello',
            'variables' => [
                'header' => 'Files wanted',
                'content' => 'Hello',
                'action_url' => '{{ settings.application_url }}',
                'action_text' => 'Upload',
            ],
        ]], $this->headers())->assertOk();

        $this->assertSame('Please send us your files', $this->inviteSubject());
        $this->assertNull(Setting::where('key', 'email_subject_reverseShareInviteMailV2.twig')->first());
    }

    public function test_the_editor_shows_the_subject_the_mail_uses(): void
    {
        $templates = $this->getJson('/api/email-templates', $this->headers())
            ->assertOk()
            ->json('data.templates');

        $invite = collect($templates)->firstWhere('id', 'reverseShareInviteMailV2');

        $this->assertSame($this->inviteSubject(), $invite['subject']);
    }

    public function test_a_subject_saved_under_the_versioned_key_is_moved(): void
    {
        Setting::create([
            'key' => 'email_subject_reverseShareInviteMailV2.twig',
            'value' => 'Edited before the fix',
            'group' => 'system.emails.subjects',
        ]);

        $migration = require database_path('migrations/2026_12_12_000000_move_versioned_email_subjects.php');
        $migration->up();

        $this->assertSame('Edited before the fix', $this->inviteSubject());
        $this->assertNull(Setting::where('key', 'email_subject_reverseShareInviteMailV2.twig')->first());
    }
}
