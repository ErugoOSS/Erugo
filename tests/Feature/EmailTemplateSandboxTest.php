<?php

namespace Tests\Feature;

use App\Mail\reverseShareInviteMail;
use App\Models\ReverseShareInvite;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

/**
 * Admin-edited email templates are saved as Twig files and rendered on the
 * server, so they run in a sandbox: values can be printed, but config,
 * PHP functions and methods are out of reach.
 */
class EmailTemplateSandboxTest extends TestCase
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

        // Each test rewrites the same template within a second, which Twig's
        // compile cache wouldn't notice.
        app('twig')->setCache(false);

        $this->admin = User::createAccount([
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => 'password',
        ], ['active' => true, 'admin' => true]);
    }

    protected function tearDown(): void
    {
        foreach (['passwordResetMail', 'accountCreatedMail', 'emailVerificationMail', 'shareDownloadedMail', 'reverseShareInviteMailV2'] as $id) {
            File::delete(storage_path("templates/emails/{$id}.twig"));
        }
        if (!$this->hadTemplatesDir) {
            File::deleteDirectory(storage_path('templates'));
        }
        parent::tearDown();
    }

    /**
     * Each test saves a different template: Twig names the compiled class
     * after the template, so within one PHP process a rewritten template
     * would keep rendering the old version.
     */
    private function saveTemplate(string $content, string $id = 'passwordResetMail'): void
    {
        $this->putJson('/api/email-templates', [[
            'id' => $id,
            'subject' => 'Reset your password',
            'content' => $content,
            'variables' => [
                'header' => 'Reset',
                'content' => $content,
                'action_url' => '{{ settings.application_url }}/reset',
                'action_text' => 'Reset password',
            ],
        ]], ['Authorization' => 'Bearer ' . JWTAuth::fromUser($this->admin)])->assertOk();
    }

    private function render(string $id = 'passwordResetMail'): string
    {
        return view("emails.{$id}", [
            'user' => $this->admin,
            'token' => 'reset-token',
            'settings' => ['application_url' => 'https://erugo.example', 'application_name' => 'Erugo'],
        ])->render();
    }

    public function test_normal_template_values_still_render(): void
    {
        $this->saveTemplate('<p>Hello {{ user.name|upper }}, your code is {{ token }}.</p>');

        $html = $this->render();

        $this->assertStringContainsString('Hello ADMIN, your code is reset-token.', $html);
        // settings come from the database here, so only check the path.
        $this->assertStringContainsString('/reset', $html);
    }

    public function test_config_cannot_be_read(): void
    {
        $this->saveTemplate('{{ config("app.key") }}', 'accountCreatedMail');

        $this->expectException(\Throwable::class);
        $html = $this->render('accountCreatedMail');

        $this->assertStringNotContainsString((string) config('app.key'), $html);
    }

    public function test_php_functions_cannot_be_called_through_filters(): void
    {
        $this->saveTemplate("{{ ['id']|map('system')|join }}", 'emailVerificationMail');

        $this->expectException(\Throwable::class);
        $this->render('emailVerificationMail');
    }

    public function test_methods_cannot_be_called_on_models(): void
    {
        $this->saveTemplate('{{ user.delete() }}', 'shareDownloadedMail');

        try {
            $this->render('shareDownloadedMail');
            $this->fail('The template ran a method');
        } catch (\Throwable $e) {
            $this->assertNotNull($this->admin->fresh(), 'The admin account was deleted by the template');
        }
    }

    public function test_saved_invite_template_renders_without_a_message(): void
    {
        // #404: with no message, invite.message is null and the sandbox
        // refused the invite mail, so it was never sent.
        $this->saveTemplate('<p>Hi {{ recipient_name }}</p>{% if invite.message %}<p>Message: {{ invite.message }}</p>{% endif %}', 'reverseShareInviteMailV2');
        $invite = ReverseShareInvite::create([
            'user_id' => $this->admin->id,
            'recipient_name' => 'Rita Recipient',
            'recipient_email' => 'rita@example.com',
            'message' => null,
            'expires_at' => now()->addDays(7),
        ]);

        $html = (new reverseShareInviteMail($this->admin, $invite, 'invite-token'))->render();

        $this->assertStringContainsString('Hi Rita', $html);
        $this->assertStringNotContainsString('Message:', $html);
    }

    public function test_built_in_templates_are_not_sandboxed(): void
    {
        // No custom template saved: the built-in one renders as before.
        $html = $this->render();

        $this->assertStringContainsString('reset-token', $html);
    }
}
