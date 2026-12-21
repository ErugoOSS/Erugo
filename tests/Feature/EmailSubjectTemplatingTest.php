<?php

namespace Tests\Feature;

use App\Mail\shareCreatedMail;
use App\Models\Setting;
use App\Models\Share;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Email subjects take the same {{ }} placeholders as the body. Admins edit
 * them, so they render in the email template sandbox: a subject that reaches
 * outside the allow-list is sent as typed, not rendered.
 */
class EmailSubjectTemplatingTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed();

        $this->admin = User::createAccount([
            'name' => 'Alice Admin',
            'email' => 'admin@example.com',
            'password' => 'password',
        ], ['active' => true, 'admin' => true]);
    }

    private function subjectFor(string $template): string
    {
        Setting::updateOrCreate(
            ['key' => 'email_subject_shareCreatedMail.twig'],
            ['value' => $template, 'group' => 'system.emails.subjects']
        );

        $share = (new Share())->forceFill(['name' => 'Holiday photos & videos']);
        $share->setRelation('user', $this->admin);

        $mail = new shareCreatedMail($this->admin, $share, ['name' => 'Bob Smith', 'email' => 'bob@example.com']);

        return $mail->envelope()->subject;
    }

    public function test_plain_subject_is_sent_unchanged(): void
    {
        $this->assertSame('You have a new share', $this->subjectFor('You have a new share'));
    }

    public function test_placeholders_render_like_in_the_body(): void
    {
        $this->assertSame(
            'Alice shared Holiday photos & videos with Bob',
            $this->subjectFor('{{ sender_name }} shared {{ share.name }} with {{ recipient_name }}')
        );
    }

    public function test_allowed_filters_and_properties_work(): void
    {
        $this->assertSame(
            'HOLIDAY PHOTOS & VIDEOS from Alice Admin',
            $this->subjectFor('{{ share.name|upper }} from {{ share.user.name }}')
        );
    }

    public function test_properties_outside_the_allow_list_are_refused(): void
    {
        foreach (['{{ share.user.password }}', '{{ user.password }}', '{{ user.remember_token }}'] as $template) {
            $subject = $this->subjectFor($template);

            $this->assertSame($template, $subject);
            $this->assertStringNotContainsString('$2y$', $subject);
        }
    }

    public function test_filters_outside_the_allow_list_are_refused(): void
    {
        $template = "{{ ['id']|map('system')|join }}";

        $this->assertSame($template, $this->subjectFor($template));
    }

    public function test_functions_outside_the_allow_list_are_refused(): void
    {
        $template = '{{ config("app.key") }}';

        $subject = $this->subjectFor($template);

        $this->assertSame($template, $subject);
        $this->assertStringNotContainsString((string) config('app.key'), $subject);
    }

    public function test_methods_cannot_be_called_on_models(): void
    {
        $template = '{{ user.delete() }}';

        $this->assertSame($template, $this->subjectFor($template));
        $this->assertNotNull($this->admin->fresh());
    }

    public function test_a_broken_template_is_sent_as_typed(): void
    {
        $this->assertSame('Hello {{ share.name', $this->subjectFor('Hello {{ share.name'));
    }
}
