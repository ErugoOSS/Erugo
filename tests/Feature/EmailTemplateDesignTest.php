<?php

namespace Tests\Feature;

use App\Mail\accountCreatedMail;
use App\Mail\reverseShareInviteMail;
use App\Models\Liveshare;
use App\Models\LiveshareInvite;
use App\Models\ReverseShareInvite;
use App\Models\Share;
use App\Models\Setting;
use App\Models\Theme;
use App\Models\User;
use App\Services\EmailConfigService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

class EmailTemplateDesignTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private array $templates;
    private array $headers;
    private string $temporaryStorage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->temporaryStorage = sys_get_temp_dir() . '/erugo-mail-' . bin2hex(random_bytes(8));
        $this->app->useStoragePath($this->temporaryStorage);
        Cache::flush();
        $this->seed();
        config(['erugo.liveshares' => true]);
        $this->admin = User::createAccount([
            'name' => 'Admin', 'email' => 'admin@example.com', 'password' => 'password',
        ], ['active' => true, 'admin' => true]);
        $this->headers = ['Authorization' => 'Bearer ' . JWTAuth::fromUser($this->admin)];
        $this->templates = collect($this->getJson('/api/email-templates', $this->headers)
            ->assertOk()->json('data.templates'))->keyBy('id')->all();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->temporaryStorage);
        parent::tearDown();
    }

    private function draft(string $id = 'accountCreatedMail'): array
    {
        return array_intersect_key($this->templates[$id], array_flip(['id', 'subject', 'design']));
    }

    private function baseDraft(): array
    {
        return ['id' => 'baseTemplate', 'design' => [
            'accent' => 'theme',
            'blocks' => [
                ['type' => 'logo', 'width' => 128],
                ['type' => 'heading', 'text' => 'Shared header {{ settings.application_name }}'],
                ['type' => 'body'],
                ['type' => 'note', 'text' => 'Shared footer'],
            ],
        ]];
    }

    public function test_shared_branding_wraps_bundled_and_designed_mail_and_tracks_the_theme(): void
    {
        Theme::query()->update(['active' => false]);
        $theme = Theme::create(['name' => 'Email test', 'active' => true, 'theme' => [
            'links' => ['default' => '#123'],
            'buttons' => ['primary' => ['default' => ['background' => 'linear-gradient(#334455, rgb(8, 4, 255))']]],
        ]]);
        $data = $this->getJson('/api/email-templates', $this->headers)->assertOk()->json('data');
        $this->assertSame('theme', $data['base']['accent']);
        $this->assertSame('inherit', $this->draft()['design']['accent']);
        $this->assertSame(['#112233', '#334455', '#0804ff'], array_slice($data['palette'], 0, 3));
        $this->assertSame('/api/app/v1/branding/logo.png', $data['logo']);
        $base = $this->baseDraft();
        $this->putJson('/api/email-templates', [$base], $this->headers)->assertOk();
        $this->assertSame($base['design'], $this->getJson('/api/email-templates', $this->headers)->json('data.base'));
        $logo = rtrim($data['globals']['settings.application_url'], '/') . $data['logo'];
        $render = fn () => (new accountCreatedMail('protected-link', $this->admin))->render();
        $check = function (string $html, string $color) use ($logo) {
            $this->assertStringContainsString('src="' . $logo . '" width="128"', $html);
            $this->assertStringContainsString($color, $html);
            $this->assertMatchesRegularExpression('~Shared header.*Account Created!.*reset-password/protected-link.*Shared footer~s', $html);
            $this->assertSame(1, substr_count($html, 'Shared footer'));
        };
        $check($render(), '#112233');

        $this->putJson('/api/email-templates', [$this->draft()], $this->headers)->assertOk();
        $theme->update(['theme' => ['links' => ['default' => '#cafe42']]]);
        $check($render(), '#cafe42');
        $base['design']['accent'] = '#456789';
        $this->putJson('/api/email-templates', [$base], $this->headers)->assertOk();
        $check($render(), '#456789');
        $mail = $this->draft();
        $mail['design']['accent'] = '#654321';
        $this->putJson('/api/email-templates', [$mail], $this->headers)->assertOk();
        $this->assertStringContainsString('background:#654321', $render());
    }

    public function test_shared_preview_uses_each_email_body_without_publishing(): void
    {
        $base = $this->baseDraft()['design'];
        foreach ($this->templates as $id => $template) {
            $sample = ['id' => $id, 'subject' => $template['subject'], 'saved' => true, 'base' => $base];
            $html = $this->postJson('/api/email-templates/preview', $sample, $this->headers)->assertOk()->json('data.html');
            $this->assertStringContainsString('src="/api/app/v1/branding/logo.png"', $html);
            $this->assertStringContainsString('Shared header', $html);
            $this->assertStringContainsString('Shared footer', $html);
            if ($id === 'emailVerificationMail') {
                $this->assertStringContainsString('482916', $html);
            }
        }
        $this->assertFileDoesNotExist(storage_path('templates/emails/base.json'));
    }

    public function test_shared_blocks_require_a_single_body_and_only_global_variables(): void
    {
        $body = ['type' => 'body'];
        foreach ([
            [['type' => 'logo']], [$body, $body], [$body + ['text' => 'Override']],
            [$body, ['type' => 'heading', 'text' => '{{ user.name }}']],
            [$body, ['type' => 'note', 'text' => '{{ settings.smtp_password }}']],
            [$body, ['type' => 'text', 'text' => 'Hidden', 'when' => 'guest']],
            [$body, ['type' => 'action', 'text' => 'Other action']],
            [$body, ['type' => 'logo', 'url' => 'https://example.com/spoof.png']],
            [$body, ['type' => 'signature', 'url' => 'https://example.com', 'text' => 'Test']],
        ] as $blocks) {
            $base = ['id' => 'baseTemplate', 'design' => ['accent' => 'theme', 'blocks' => $blocks]];
            $this->postJson('/api/email-templates/preview', $this->draft() + ['base' => $base['design']], $this->headers)
                ->assertUnprocessable();
            $this->putJson('/api/email-templates', [$this->draft(), $base], $this->headers)
                ->assertUnprocessable()->assertJsonPath('id', 'baseTemplate');
        }
        $this->assertFileDoesNotExist(storage_path('templates/emails/base.json'));
        $this->assertFileDoesNotExist(storage_path('templates/emails/accountCreatedMail.twig'));
    }

    public function test_rich_text_preserves_spaces_variables_and_character_styles_in_the_design_and_mail(): void
    {
        $draft = $this->draft();
        $draft['design']['blocks'][0] = ['type' => 'text', 'text' => 'A large {{ user.name }} <b>!', 'runs' => [
            ['text' => 'A', 'font' => 'Georgia', 'size' => 28, 'color' => '#123456', 'bold' => true],
            ['text' => ' large '],
            ['text' => '{{ user.name }}', 'italic' => true, 'underline' => true, 'strike' => true],
            ['text' => ' '],
            ['text' => '<b>!', 'bold' => false],
        ]];
        $this->putJson('/api/email-templates', [$draft], $this->headers)->assertOk();
        $saved = collect($this->getJson('/api/email-templates', $this->headers)->json('data.templates'))
            ->firstWhere('id', $draft['id']);
        $this->assertSame($draft['design'], $saved['design']);
        $html = (new accountCreatedMail('token', $this->admin))->render();
        $this->assertStringContainsString('font-family:Georgia, serif;font-size:28px;color:#123456;font-weight:700">A</span> large ', $html);
        $this->assertStringContainsString('font-style:italic;text-decoration:underline line-through">Admin</span> ', $html);
        $this->assertStringContainsString('font-weight:400">&lt;b&gt;!</span>', $html);
    }

    public function test_email_title_styles_and_alignment_survive_preview_save_and_delivery(): void
    {
        $draft = $this->draft();
        $draft['design']['accent'] = '#123456';
        $draft['design']['header'] = [
            'type' => 'title', 'text' => 'Welcome {{ user.name }} <team>', 'align' => 'left',
            'runs' => [
                ['text' => 'Welcome ', 'font' => 'Georgia', 'size' => 20, 'bold' => false],
                ['text' => '{{ user.name }}', 'color' => '#456789', 'italic' => true],
                ['text' => ' <team>'],
            ],
        ];
        $preview = $this->postJson('/api/email-templates/preview', $draft, $this->headers)
            ->assertOk()->json('data.html');
        $this->assertFileDoesNotExist(storage_path('templates/emails/accountCreatedMail.twig'));
        $this->putJson('/api/email-templates', [$draft], $this->headers)->assertOk();
        $saved = collect($this->getJson('/api/email-templates', $this->headers)->json('data.templates'))
            ->firstWhere('id', $draft['id']);
        $this->assertSame($draft['design'], $saved['design']);
        $mail = (new accountCreatedMail('link', $this->admin))->render();
        foreach (['Alex Morgan' => $preview, 'Admin' => $mail] as $name => $html) {
            $this->assertStringContainsString('display:block;text-align:left;color:#123456', $html);
            $this->assertStringContainsString('font-family:Georgia, serif;font-size:20px;font-weight:400">Welcome </span>', $html);
            $this->assertStringContainsString('color:#456789;font-style:italic">' . $name . '</span> &lt;team&gt;', $html);
        }
    }

    public function test_email_title_rejects_unsafe_styles_invalid_fields_and_unknown_variables(): void
    {
        $draft = $this->draft();
        $valid = ['type' => 'title', 'text' => 'Welcome'];
        foreach ([
            ['align' => 'right;color:red'],
            ['type' => 'heading'],
            ['when' => 'guest'],
            ['text' => str_repeat('a', 301)],
            ['text' => '{{ user.password }}'],
            ['runs' => [['text' => 'Welcome', 'font' => 'Arial;display:none']]],
            ['runs' => [['text' => 'Something else']]],
        ] as $invalid) {
            $draft['design']['header'] = $invalid + $valid;
            $this->postJson('/api/email-templates/preview', $draft, $this->headers)->assertUnprocessable();
            $this->putJson('/api/email-templates', [$draft], $this->headers)->assertUnprocessable();
        }
        $this->assertFileDoesNotExist(storage_path('templates/emails/accountCreatedMail.twig'));
    }

    public function test_unsafe_or_inconsistent_formatting_is_rejected_before_preview_and_save(): void
    {
        $draft = $this->draft();
        foreach ([
            [['text' => 't', 'font' => 'Arial;display:none']],
            [['text' => 't', 'size' => 73]],
            [['text' => 't', 'bold' => 'true']],
            [['text' => 't', 'color' => '#ffffff;']],
            [['text' => 't', 'html' => '<i>']],
            [['text' => 't', 'style' => 'display:none']],
            [['text' => '{{ user.'], ['text' => 'name }}', 'bold' => true]],
            [['text' => '{{ user.password }}']],
            [['text' => 'different']],
        ] as $runs) {
            $text = implode('', array_column($runs, 'text'));
            $draft['design']['blocks'][0] = ['type' => 'text', 'text' => $text === 'different' ? 't' : $text, 'runs' => $runs];
            $this->postJson('/api/email-templates/preview', $draft, $this->headers)->assertUnprocessable();
            $this->putJson('/api/email-templates', [$draft], $this->headers)->assertUnprocessable();
        }
    }

    public function test_every_bundled_design_and_saved_email_can_be_previewed_without_saving(): void
    {
        $this->assertCount(11, $this->templates);
        foreach ($this->templates as $id => $template) {
            $draft = $this->draft($id);
            $html = $this->postJson('/api/email-templates/preview', $draft + ['fallback' => 'Draft fallback'], $this->headers)
                ->assertOk()->json('data.html');
            $this->assertStringNotContainsString('{{', $html);
            if ($id === 'emailVerificationMail') {
                $this->assertStringContainsString('482916', $html);
                $this->assertStringNotContainsString('Draft fallback', $html);
            } else {
                $this->assertStringContainsString('Draft fallback', $html);
                $this->assertSame(2, substr_count($html, '<a '), $id);
            }
            unset($draft['design']);
            $this->postJson('/api/email-templates/preview', $draft + ['saved' => true], $this->headers)->assertOk();
            $this->assertFileDoesNotExist(storage_path("templates/emails/$id.twig"));
        }
    }

    public function test_design_round_trips_and_the_real_mailable_escapes_values_and_uses_the_locked_link(): void
    {
        $draft = $this->draft();
        $draft['subject'] = 'Welcome {{ user.first_name }} to {{ settings.application_name }}';
        $draft['design']['blocks'][0]['text'] = '<b>Hello {{ user.name }}</b>';
        $draft['design']['blocks'][] = ['type' => 'image', 'url' => 'https://example.com/logo.png', 'text' => 'Logo'];
        $this->putJson('/api/email-templates', [$draft], $this->headers)->assertOk();
        $saved = collect($this->getJson('/api/email-templates', $this->headers)->json('data.templates'))
            ->firstWhere('id', $draft['id']);
        $this->assertSame($draft['design'], $saved['design']);
        $this->admin->name = "Alex\r\nSmith <i>";
        $mail = new accountCreatedMail('real-token', $this->admin);
        $this->assertStringStartsWith('Welcome Alex Smith to ', $mail->envelope()->subject);
        $html = $mail->render();
        $this->assertStringContainsString('&lt;b&gt;Hello Alex', $html);
        $this->assertStringContainsString('Smith &lt;i&gt;&lt;/b&gt;', $html);
        $this->assertStringContainsString('/reset-password/real-token', $html);
        $this->assertStringContainsString('https://example.com/logo.png', $html);

        // The same worker must not send the earlier cached body after a second save.
        $draft['design']['header'] = 'New heading';
        $this->putJson('/api/email-templates', [$draft], $this->headers)->assertOk();
        $this->assertStringContainsString('New heading', (new accountCreatedMail('next', $this->admin))->render());
    }

    public function test_reverse_invite_keeps_both_paths_and_the_unversioned_subject(): void
    {
        $draft = $this->draft('reverseShareInviteMailV2');
        $draft['subject'] = 'From {{ sender_name }}';
        $this->putJson('/api/email-templates', [$draft], $this->headers)->assertOk();
        $invite = (new ReverseShareInvite())->forceFill(['id' => 2, 'recipient_name' => 'Lee', 'message' => 'Hello']);
        foreach ([true, false] as $existing) {
            $mail = new reverseShareInviteMail($this->admin, $invite, 'guest', $existing);
            $this->assertSame('From Admin', $mail->envelope()->subject);
            $html = $mail->render();
            $this->assertStringContainsString($existing ? '?invite_id=2' : '?invite_token=guest', $html);
            $this->assertStringContainsString($existing ? 'Log In &amp; Upload' : 'Accept Request', $html);
            $this->assertStringContainsString('Message: Hello', $html);
        }
    }

    public function test_every_offered_field_can_be_rendered_by_its_mailable(): void
    {
        $share = (new Share())->forceFill([
            'id' => 16, 'name' => 'Photos', 'description' => 'Trip', 'long_id' => 'abc',
            'download_limit' => 2, 'download_count' => 1, 'size' => 1234,
            'created_at' => now(), 'expires_at' => now()->addDays(3),
        ])->setRelation('user', $this->admin)->setRelation('files', collect([1]));
        $invite = (new ReverseShareInvite())->forceFill([
            'id' => 23, 'message' => 'Hello', 'recipient_name' => 'Jamie', 'recipient_email' => 'jamie@example.com',
            'expires_at' => now()->addDays(2),
        ])->setRelation('user', $this->admin);
        $live = (new LiveshareInvite())->forceFill([
            'id' => 7, 'email' => 'jamie@example.com', 'role' => 'editor', 'expires_at' => now()->addDays(2),
        ])->setRelation('liveshare', new Liveshare(['name' => 'Studio']));

        foreach ($this->templates as $id => $template) {
            $args = match ($id) {
                'accountCreatedMail', 'passwordResetMail', 'emailVerificationMail' => ['123456', $this->admin],
                'shareCreatedMail' => [$this->admin, $share, ['name' => 'Jamie', 'email' => 'jamie@example.com']],
                'reverseShareInviteMailV2' => [$this->admin, $invite, null, true],
                'liveshareInviteMail' => [$live, $this->admin, 'https://example.com/live'],
                default => [$share],
            };
            $class = 'App\\Mail\\' . $template['name'];
            $draft = $this->draft($id);
            $fields = array_map(fn ($key) => "$key=[{{ $key }}]", array_keys($template['examples']));
            $draft['design']['blocks'][] = ['type' => 'text', 'text' => implode(' ', $fields)];
            $this->putJson('/api/email-templates', [$draft], $this->headers)->assertOk();
            $html = (new $class(...$args))->render();
            $this->assertStringNotContainsString('=[]', $html, $id);
            $this->assertStringContainsString(array_key_first($template['examples']) . '=[', $html);
        }
    }

    public function test_invalid_blocks_and_variables_cannot_reach_preview_or_partial_save(): void
    {
        $draft = $this->draft('passwordResetMail');
        foreach ([
            ['type' => 'text', 'text' => '{{ user.password }}'],
            ['type' => 'text', 'text' => '{{ share.name }}'],
            ['type' => 'text', 'text' => '{{ user.email|raw }}'],
            ['type' => 'text', 'text' => '{% endblock %}'],
            ['type' => 'image', 'text' => 'Logo', 'url' => 'javascript:alert(1)'],
            ['type' => 'action', 'text' => 'Another link'],
            ['type' => 'divider', 'color' => 'red;display:none'],
        ] as $block) {
            $bad = $draft;
            $bad['design']['blocks'][] = $block;
            $this->postJson('/api/email-templates/preview', $bad, $this->headers)->assertUnprocessable();
            $this->putJson('/api/email-templates', [$this->draft(), $bad], $this->headers)->assertUnprocessable();
        }
        $this->assertFileDoesNotExist(storage_path('templates/emails/accountCreatedMail.twig'));
        array_pop($draft['design']['blocks']);
        $this->postJson('/api/email-templates/test', $draft, $this->headers)->assertUnprocessable();
        $verify = $this->draft('emailVerificationMail');
        array_splice($verify['design']['blocks'], 3, 1);
        $this->postJson('/api/email-templates/preview', $verify, $this->headers)->assertUnprocessable();
    }

    public function test_test_send_uses_only_sample_data_the_current_admin_and_unsaved_changes(): void
    {
        $mailer = Mail::mailer('array');
        $this->mock(EmailConfigService::class, function ($mock) use ($mailer) {
            $mock->shouldReceive('configureMailer')->once()->andReturn($mailer);
            $mock->shouldReceive('configureMailable')->once()->andReturnUsing(fn ($mail) => $mail->from('test@example.com'));
        });
        $draft = $this->draft();
        $draft['subject'] = 'Welcome {{ user.name }}';
        $draft['design']['header'] = 'Unpublished heading';
        $draft['base'] = $this->baseDraft()['design'];
        $this->postJson('/api/email-templates/test', $draft + ['to' => 'other@example.com'], $this->headers)->assertUnprocessable();
        $this->postJson('/api/email-templates/test', $draft, $this->headers)->assertOk();
        $message = $mailer->getSymfonyTransport()->messages()->sole()->getOriginalMessage();
        $this->assertSame('[Test] Welcome Alex Morgan', $message->getSubject());
        $this->assertCount(1, $message->getTo());
        $this->assertSame($this->admin->email, $message->getTo()[0]->getAddress());
        $this->assertStringContainsString('Unpublished heading', $message->getHtmlBody());
        $this->assertStringContainsString('Shared footer', $message->getHtmlBody());
        $this->assertFileDoesNotExist(storage_path('templates/emails/base.json'));
        $this->assertStringContainsString('/reset-password/example-only', $message->getHtmlBody());
        $this->assertFileDoesNotExist(storage_path('templates/emails/accountCreatedMail.twig'));
        $this->assertNotSame($draft['subject'], Setting::where('key', 'email_subject_accountCreatedMail.twig')->value('value'));
    }

    public function test_subject_changes_and_alternate_samples_keep_the_live_body(): void
    {
        $draft = ['id' => 'shareCreatedMail', 'subjectOnly' => true, 'subject' => 'For {{ recipient.name }}'];
        $sample = $this->postJson('/api/email-templates/preview', $draft + ['scenario' => 'singleFile'], $this->headers)
            ->assertOk()->json('data');
        $this->assertSame('For Jamie Chen', $sample['subject']);
        $this->assertStringContainsString('shared 1 file with you', $sample['html']);
        $this->putJson('/api/email-templates', [$draft], $this->headers)->assertOk();
        $this->assertFileDoesNotExist(storage_path('templates/emails/shareCreatedMail.twig'));

        foreach (["bad\r\nreply", '{{ settings.smtp_password }}', '{{ token }}', '{{ code }}'] as $subject) {
            $draft['subject'] = $subject;
            $this->putJson('/api/email-templates', [$draft], $this->headers)->assertUnprocessable();
        }

        $invite = $this->draft('reverseShareInviteMailV2');
        $sample = $this->postJson('/api/email-templates/preview', $invite + ['scenario' => 'existing'], $this->headers)
            ->assertOk()->json('data');
        $this->assertStringContainsString('invite_id=23', $sample['html']);
        $this->assertStringNotContainsString('invite_token', $sample['html']);
        $this->postJson('/api/email-templates/preview', $invite + ['scenario' => 'once'], $this->headers)
            ->assertUnprocessable();
    }

    public function test_transport_failures_are_redacted_and_tests_are_rate_limited(): void
    {
        $this->mock(EmailConfigService::class, function ($mock) {
            $mock->shouldReceive('configureMailer')->times(5)->andThrow(new \RuntimeException('private SMTP details'));
        });
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/email-templates/test', $this->draft(), $this->headers)
                ->assertStatus(502)->assertDontSee('private SMTP details');
        }
        $this->postJson('/api/email-templates/test', $this->draft(), $this->headers)->assertTooManyRequests();
        $this->postJson('/api/email-templates/preview', $this->draft(), $this->headers)->assertOk();
    }

    public function test_legacy_templates_stay_in_source_mode_and_only_saved_source_can_be_previewed(): void
    {
        $data = $this->templates['accountCreatedMail'];
        $legacy = array_intersect_key($data, array_flip(['id', 'subject', 'content', 'variables']));
        $legacy['variables']['content'] = '<p>{{ user.name|upper }}</p>';
        $legacy['variables']['action_url'] = 'https://other.example';
        $this->putJson('/api/email-templates', [$legacy, $this->baseDraft()], $this->headers)->assertOk();
        $template = collect($this->getJson('/api/email-templates', $this->headers)->json('data.templates'))
            ->firstWhere('id', $legacy['id']);
        $this->assertNull($template['design']);
        $this->assertSame($legacy['variables']['content'], $template['variables']['content']);
        $this->postJson('/api/email-templates/preview', $legacy, $this->headers)->assertUnprocessable();
        $legacy['variables']['content'] = 'Never from request';
        $html = $this->postJson('/api/email-templates/preview', $legacy + ['saved' => true], $this->headers)
            ->assertOk()->json('data.html');
        $this->assertStringContainsString('ALEX MORGAN', $html);
        $this->assertStringContainsString('Shared header', $html);
        $this->assertStringNotContainsString('Never from request', $html);
        $this->assertStringNotContainsString('other.example', $html);
    }

    public function test_access_and_hidden_templates_are_checked_on_both_endpoints(): void
    {
        config(['erugo.liveshares' => false]);
        $member = User::createAccount(['name' => 'Member', 'email' => 'member@example.com', 'password' => 'password']);
        foreach (['preview', 'test'] as $route) {
            $url = "/api/email-templates/$route";
            $this->postJson($url, $this->draft('liveshareInviteMail'), $this->headers)->assertNotFound();
            $this->postJson($url, ['id' => 'layout', 'subject' => 'Hi'], $this->headers)->assertNotFound();
            app('auth')->forgetGuards();
            app('tymon.jwt')->unsetToken();
            app('tymon.jwt.auth')->unsetToken();
            $this->postJson($url, $this->draft(), ['Authorization' => 'Bearer ' . JWTAuth::fromUser($member)])->assertForbidden();
            app('auth')->forgetGuards();
            app('tymon.jwt')->unsetToken();
            app('tymon.jwt.auth')->unsetToken();
        }
    }
}
