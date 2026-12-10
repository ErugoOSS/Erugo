<?php

namespace Tests\Feature;

use App\Mail\accountCreatedMail;
use App\Mail\emailVerificationMail;
use App\Mail\liveshareInviteMail;
use App\Mail\passwordResetMail;
use App\Mail\reverseShareInviteMail;
use App\Mail\shareCreatedMail;
use App\Mail\shareDeletedWarningMail;
use App\Mail\shareDeletionWarningMail;
use App\Mail\shareDownloadedMail;
use App\Mail\shareExpiredWarningMail;
use App\Mail\shareExpiryWarningMail;
use App\Models\Liveshare;
use App\Models\LiveshareInvite;
use App\Models\ReverseShareInvite;
use App\Models\Setting;
use App\Models\Share;
use App\Models\User;
use App\Services\EmailTranslator;
use App\Services\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

class EmailLanguageTest extends TestCase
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
        app('twig')->setCache(false);

        $this->admin = User::createAccount([
            'name' => 'Admin & Co',
            'email' => 'admin@example.com',
            'password' => 'password',
        ], ['active' => true, 'admin' => true]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(storage_path('templates/lang'));
        File::delete(storage_path('templates/emails/shareCreatedMail.twig'));
        File::delete(storage_path('templates/emails/reverseShareInviteMailV2.twig'));
        if (!$this->hadTemplatesDir) {
            File::deleteDirectory(storage_path('templates'));
        }
        parent::tearDown();
    }

    private function language(string $code): void
    {
        Setting::updateOrCreate(['key' => 'default_language'], ['value' => $code, 'group' => 'ui']);
        app(SettingsService::class)->clearCache();
    }

    private function headers(?User $user = null): array
    {
        return ['Authorization' => 'Bearer ' . JWTAuth::fromUser($user ?? $this->admin)];
    }

    private function share(): Share
    {
        $share = new Share(['name' => 'R&D files']);
        $share->forceFill(['long_id' => 'abc', 'file_count' => 2, 'download_count' => 1, 'expires_at' => now()->addDays(3)]);
        $share->setRelation('user', $this->admin);

        return $share;
    }

    /** @return Mailable[] */
    private function mailables(): array
    {
        $reverse = new ReverseShareInvite();
        $reverse->forceFill(['id' => 1, 'recipient_name' => 'Rob', 'message' => 'Hi']);

        $liveshare = new Liveshare();
        $liveshare->forceFill(['name' => 'Plans']);
        $invite = new LiveshareInvite();
        $invite->forceFill(['role' => 'viewer']);
        $invite->setRelation('liveshare', $liveshare);

        return [
            new accountCreatedMail('token', $this->admin),
            new emailVerificationMail('123456', $this->admin),
            new liveshareInviteMail($invite, $this->admin, 'https://erugo.example/i'),
            new passwordResetMail('token', $this->admin),
            new reverseShareInviteMail($this->admin, $reverse, 'token'),
            new shareCreatedMail($this->admin, $this->share(), ['name' => 'Rob', 'email' => 'rob@example.com']),
            new shareDeletedWarningMail($this->share()),
            new shareDeletionWarningMail($this->share()),
            new shareDownloadedMail($this->share()),
            new shareExpiredWarningMail($this->share()),
            new shareExpiryWarningMail($this->share()),
        ];
    }

    public function test_every_email_renders_in_each_shipped_language(): void
    {
        foreach (['en', 'fr'] as $code) {
            $this->language($code);
            foreach ($this->mailables() as $mail) {
                $name = $code . ' ' . class_basename($mail);
                $html = $mail->render();

                $this->assertStringContainsString('<html lang="' . $code . '">', $html, $name);
                // A missing text would print its key, a missing value its placeholder.
                $this->assertDoesNotMatchRegularExpression('/>\s*[a-z_]+\.[a-z_]+\s*</', $html, $name);
                $this->assertDoesNotMatchRegularExpression('/\{(name|app|sender|count|share|delay|role|liveshare)\}/', $html, $name);
                $this->assertStringNotContainsString('&amp;amp;', $html, $name);
                $this->assertSame(
                    EmailTranslator::lines($code)['subject.' . class_basename($mail)],
                    $mail->envelope()->subject,
                    $name
                );
            }
        }
    }

    public function test_languages_without_texts_are_sent_in_english(): void
    {
        $this->language('de');

        $this->assertSame('en', EmailTranslator::locale());
        $this->assertSame('Reset your password', EmailTranslator::subject('passwordResetMail'));
    }

    public function test_texts_an_admin_wrote_win(): void
    {
        $this->language('fr');
        Setting::updateOrCreate(['key' => 'email_subject_passwordResetMail.twig'], ['value' => 'Mine', 'group' => 'system.emails.subjects']);
        Setting::updateOrCreate(['key' => 'email_template_fallback_text'], ['value' => 'My fallback', 'group' => 'system.emails']);

        $this->assertSame('Mine', EmailTranslator::subject('passwordResetMail'));
        $this->assertSame('My fallback', EmailTranslator::fallbackText());
    }

    public function test_saving_a_template_keeps_an_unchanged_subject_translated(): void
    {
        $this->language('fr');
        $translated = EmailTranslator::subject('reverseShareInviteMail');
        $save = fn (string $subject) => $this->putJson('/api/email-templates', [[
            'id' => 'reverseShareInviteMailV2',
            'subject' => $subject,
            'content' => 'x',
            'variables' => ['header' => 'H', 'content' => 'C', 'action_url' => 'U', 'action_text' => 'T'],
        ]], $this->headers())->assertOk();

        $save($translated);
        $this->language('en');
        $this->assertSame('You have been invited to share files', EmailTranslator::subject('reverseShareInviteMail'));

        // The mail is sent with this subject, not one named after the V2 template.
        $save('Send me your files');
        $this->assertSame('Send me your files', EmailTranslator::subject('reverseShareInviteMail'));
    }

    public function test_admin_can_add_edit_and_delete_a_language(): void
    {
        $this->postJson('/api/email-languages', ['code' => 'pt-BR', 'name' => 'Português'], $this->headers())->assertOk();
        $this->putJson('/api/email-languages/pt-BR', ['lines' => ['greeting' => 'Olá {name},']], $this->headers())->assertOk();

        $this->language('pt-BR');
        $this->assertSame('Olá Ann,', html_entity_decode(EmailTranslator::t('greeting', ['name' => 'Ann'])));
        foreach ($this->mailables() as $mail) {
            $mail->render();
        }

        $this->deleteJson('/api/email-languages/pt-BR', [], $this->headers())->assertStatus(409);
        $this->language('en');
        $this->deleteJson('/api/email-languages/pt-BR', [], $this->headers())->assertOk();
        $this->assertFalse(EmailTranslator::exists('pt-BR'));
    }

    public function test_a_new_language_can_be_picked_for_emails(): void
    {
        $this->postJson('/api/email-languages', ['code' => 'es', 'name' => 'Español'], $this->headers())->assertOk();
        $this->putJson('/api/email-languages/active', ['code' => 'es'], $this->headers())
            ->assertOk()->assertJsonPath('data.active', 'es');
        $this->deleteJson('/api/email-languages/es', [], $this->headers())->assertStatus(409);
        $this->putJson('/api/email-languages/active', ['code' => 'zz'], $this->headers())->assertStatus(404);
        $this->putJson('/api/email-languages/active', ['code' => ''], $this->headers())
            ->assertOk()->assertJsonPath('data.active', 'en');
    }

    public function test_edited_english_texts_fill_the_gaps_of_other_languages(): void
    {
        $this->putJson('/api/email-languages/en', ['lines' => ['not_downloaded' => 'Nobody has it.']], $this->headers())->assertOk();
        $this->postJson('/api/email-languages', ['code' => 'es', 'name' => 'Español'], $this->headers())->assertOk();

        $this->assertSame('Nobody has it.', EmailTranslator::lines('es')['not_downloaded']);
    }

    public function test_invalid_input_is_refused(): void
    {
        foreach (['../x', 'en/..', 'EN', "es\n", 'a'] as $code) {
            $this->assertFalse(EmailTranslator::isValidCode($code), json_encode($code));
        }
        $this->postJson('/api/email-languages', ['code' => '../x', 'name' => 'X'], $this->headers())->assertStatus(422);
        $this->postJson('/api/email-languages', ['code' => 'fr', 'name' => 'X'], $this->headers())->assertStatus(409);
        $this->putJson('/api/email-languages/fr', ['lines' => ['greeting' => 'Salut']], $this->headers())->assertStatus(422);
        $this->putJson('/api/email-languages/fr', ['lines' => ['greeting' => str_repeat('a', 501)]], $this->headers())->assertStatus(422);
        $this->deleteJson('/api/email-languages/fr', [], $this->headers())->assertStatus(404);
    }

    public function test_only_admins_manage_languages(): void
    {
        $user = User::createAccount(['name' => 'U', 'email' => 'u@example.com', 'password' => 'password'], ['active' => true]);

        $this->getJson('/api/email-languages')->assertStatus(401);
        $this->getJson('/api/email-languages', $this->headers($user))->assertStatus(403);
    }

    public function test_translations_are_escaped_and_take_no_objects(): void
    {
        $this->postJson('/api/email-languages', ['code' => 'es', 'name' => 'Español'], $this->headers())->assertOk();
        $this->putJson('/api/email-languages/es', ['lines' => ['not_downloaded' => '<script>x</script>']], $this->headers())->assertOk();
        $this->language('es');

        $this->assertStringNotContainsString('<script>', EmailTranslator::t('not_downloaded'));
        $this->assertStringNotContainsString('<b>', EmailTranslator::t('greeting', ['name' => '<b>']));
        $this->assertStringNotContainsString('admin@example.com', EmailTranslator::t('greeting', ['name' => $this->admin]));
    }

    public function test_edited_templates_can_use_translations(): void
    {
        $content = "<p>{{ t('greeting', {name: user.name}) }} {{ t('not_downloaded') }}</p>";
        $this->putJson('/api/email-templates', [[
            'id' => 'shareCreatedMail',
            'subject' => 'S',
            'content' => $content,
            'variables' => ['header' => 'H', 'content' => $content, 'action_url' => 'U', 'action_text' => 'T'],
        ]], $this->headers())->assertOk();

        $html = view('emails.shareCreatedMail', ['user' => $this->admin, 'settings' => []])->render();

        $this->assertStringContainsString('It has not been downloaded.', html_entity_decode($html));
        $this->assertStringContainsString('Hello Admin &amp; Co,', $html);
    }
}
