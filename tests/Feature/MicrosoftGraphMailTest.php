<?php

namespace Tests\Feature;

use App\Jobs\sendEmail;
use App\Mail\passwordResetMail;
use App\Mail\Transport\MicrosoftGraphException;
use App\Models\Setting;
use App\Models\User;
use App\Services\EmailConfigService;
use App\Settings\SettingAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

/**
 * Mail through Microsoft 365 with the Graph API: the sign-in, the sendMail
 * request, the error messages, and that the client secret and the access
 * token never leave the server. SMTP must work as before.
 */
class MicrosoftGraphMailTest extends TestCase
{
    use RefreshDatabase;

    private const TENANT = '11111111-2222-3333-4444-555555555555';
    private const CLIENT = 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee';
    private const SECRET = 'graph-secret~do-not-leak';
    private const TOKEN = 'eyJ0eXAi.access-token-do-not-leak';
    private const SENDER = 'noreply@contoso.com';
    private const TOKEN_URL = 'https://login.microsoftonline.com/' . self::TENANT . '/oauth2/v2.0/token';
    private const SEND_URL = 'https://graph.microsoft.com/v1.0/users/noreply%40contoso.com/sendMail';

    private User $admin;

    /** @var list<string> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed();

        $this->admin = User::createAccount([
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => 'password',
        ], ['active' => true, 'admin' => true]);

        Event::listen(MessageLogged::class, function (MessageLogged $event) {
            $this->logged[] = $event->message . ' ' . json_encode($event->context);
        });
    }

    private function useGraph(array $overrides = []): void
    {
        $values = $overrides + [
            'mail_transport' => 'microsoft_graph',
            'mail_graph_tenant_id' => self::TENANT,
            'mail_graph_client_id' => self::CLIENT,
            'mail_graph_client_secret' => self::SECRET,
            'mail_graph_sender' => self::SENDER,
            'smtp_sender_name' => 'Erugo',
            'smtp_sender_address' => 'old-smtp-sender@example.com',
        ];
        foreach ($values as $key => $value) {
            Setting::where('key', $key)->update(['value' => $value]);
        }
        Cache::flush();
    }

    private function fakeMicrosoft(?callable $send = null, ?callable $token = null): void
    {
        Http::fake(function (Request $request) use ($send, $token) {
            if (str_starts_with($request->url(), 'https://login.microsoftonline.com/')) {
                return $token
                    ? $token($request)
                    : Http::response(['token_type' => 'Bearer', 'expires_in' => 3599, 'access_token' => self::TOKEN]);
            }

            return $send ? $send($request) : Http::response('', 202);
        });
    }

    private function bearer(): array
    {
        return ['Authorization' => 'Bearer ' . JWTAuth::fromUser($this->admin)];
    }

    private function graphMailer()
    {
        return (new EmailConfigService())->configureMailer();
    }

    private function sendHtml(string $html): void
    {
        $this->graphMailer()->html($html, fn ($m) => $m->to('a@example.com')->from(self::SENDER)->subject('s'));
    }

    /** @return list<Request> */
    private function sendRequests(): array
    {
        return Http::recorded(fn (Request $r) => str_starts_with($r->url(), 'https://graph.microsoft.com/'))
            ->map(fn ($pair) => $pair[0])->values()->all();
    }

    private function tokenRequests(): array
    {
        return Http::recorded(fn (Request $r) => str_starts_with($r->url(), 'https://login.microsoftonline.com/'))
            ->map(fn ($pair) => $pair[0])->values()->all();
    }

    private function assertNoSecretsIn(string $text): void
    {
        $this->assertStringNotContainsString(self::SECRET, $text);
        $this->assertStringNotContainsString(self::TOKEN, $text);
    }

    public function test_new_installs_send_with_smtp(): void
    {
        $this->assertSame('smtp', Setting::where('key', 'mail_transport')->value('value'));
        $this->assertSame('system.smtp', Setting::where('key', 'mail_graph_client_secret')->value('group'));
        $this->assertTrue(SettingAccess::isSecret('mail_graph_client_secret'));
    }

    public function test_smtp_is_unchanged(): void
    {
        Http::fake();
        Setting::where('key', 'smtp_host')->update(['value' => 'smtp.example.com']);
        Setting::where('key', 'smtp_sender_address')->update(['value' => 'erugo@example.com']);
        Cache::flush();

        $service = new EmailConfigService();
        $this->assertFalse($service->usesMicrosoftGraph());
        $this->assertInstanceOf(EsmtpTransport::class, $service->configureMailer()->getSymfonyTransport());

        $mailable = $service->configureMailable(new passwordResetMail('token', $this->admin));
        $this->assertSame('erugo@example.com', $mailable->from[0]['address']);

        Http::assertNothingSent();
    }

    public function test_token_request_uses_client_credentials(): void
    {
        $this->useGraph();
        $this->fakeMicrosoft();

        sendEmail::dispatch('someone@example.com', passwordResetMail::class, ['token' => 'reset-token', 'user' => $this->admin]);

        $tokens = $this->tokenRequests();
        $this->assertCount(1, $tokens);
        $this->assertSame(self::TOKEN_URL, $tokens[0]->url());
        $this->assertSame('POST', $tokens[0]->method());
        $this->assertTrue($tokens[0]->isForm());
        $this->assertSame([
            'client_id' => self::CLIENT,
            'client_secret' => self::SECRET,
            'scope' => 'https://graph.microsoft.com/.default',
            'grant_type' => 'client_credentials',
        ], $tokens[0]->data());
    }

    public function test_an_erugo_mail_goes_out_through_graph(): void
    {
        $this->useGraph();
        $this->fakeMicrosoft();

        sendEmail::dispatch('someone@example.com', passwordResetMail::class, ['token' => 'reset-token', 'user' => $this->admin]);

        $sends = $this->sendRequests();
        $this->assertCount(1, $sends);
        $this->assertSame(self::SEND_URL, $sends[0]->url());
        $this->assertSame('Bearer ' . self::TOKEN, $sends[0]->header('Authorization')[0]);

        $data = $sends[0]->data();
        $this->assertFalse($data['saveToSentItems']);
        $this->assertSame([['emailAddress' => ['address' => 'someone@example.com']]], $data['message']['toRecipients']);
        // The From is the mailbox Erugo signs in to, not the old SMTP sender,
        // and no name: Exchange shows the mailbox's own display name.
        $this->assertSame(['emailAddress' => ['address' => self::SENDER]], $data['message']['from']);
        $this->assertSame('HTML', $data['message']['body']['contentType']);
        $this->assertStringContainsString('reset-token', $data['message']['body']['content']);
        $this->assertNotSame('', $data['message']['subject']);
    }

    public function test_one_token_is_used_for_several_mails_and_stored_encrypted(): void
    {
        $this->useGraph();
        $this->fakeMicrosoft();

        for ($i = 0; $i < 3; $i++) {
            sendEmail::dispatch("person{$i}@example.com", passwordResetMail::class, ['token' => 't', 'user' => $this->admin]);
        }

        $this->assertCount(1, $this->tokenRequests());
        $this->assertCount(3, $this->sendRequests());

        // The token is in the cache, but not as plain text.
        $store = Cache::getStore();
        $this->assertInstanceOf(\Illuminate\Cache\ArrayStore::class, $store);
        $tokens = array_filter(
            (fn () => $this->storage)->call($store),
            fn ($key) => str_contains($key, 'mail-graph-token:'),
            ARRAY_FILTER_USE_KEY
        );
        $this->assertCount(1, $tokens);
        $dump = serialize($tokens);
        $this->assertNoSecretsIn($dump);
    }

    public function test_a_new_secret_signs_in_again(): void
    {
        $this->useGraph();
        $this->fakeMicrosoft();

        $this->sendHtml('<p>one</p>');
        $this->useGraph(['mail_graph_client_secret' => 'another-secret']);
        $this->sendHtml('<p>two</p>');

        $this->assertCount(2, $this->tokenRequests());
    }

    public function test_an_expired_token_is_renewed_once(): void
    {
        $this->useGraph();
        $calls = 0;
        $this->fakeMicrosoft(function () use (&$calls) {
            return ++$calls === 1
                ? Http::response(['error' => ['code' => 'InvalidAuthenticationToken', 'message' => 'Lifetime validation failed']], 401)
                : Http::response('', 202);
        });

        $this->sendHtml('<p>hi</p>');

        $this->assertCount(2, $this->tokenRequests());
        $this->assertCount(2, $this->sendRequests());
    }

    public function test_send_mail_payload(): void
    {
        $this->useGraph();
        $this->fakeMicrosoft();

        $email = (new Email())
            ->from(new Address(self::SENDER, 'Erugo'))
            ->to(new Address('to@example.com', 'To Person'), 'to2@example.com')
            ->cc('cc@example.com')
            ->bcc('bcc@example.com')
            ->replyTo(new Address('reply@example.com', 'Reply Here'))
            ->subject('Files for you')
            ->text('plain text')
            ->html('<p>html body</p>')
            ->attach('file content', 'notes.txt', 'text/plain')
            ->embed('PNGDATA', 'logo', 'image/png');
        $email->getHeaders()->addTextHeader('X-Erugo-Test', 'yes');
        $email->getHeaders()->addTextHeader('Precedence', 'bulk');

        $this->graphMailer()->getSymfonyTransport()->send($email);

        $message = $this->sendRequests()[0]->data()['message'];

        $this->assertSame('Files for you', $message['subject']);
        $this->assertSame(['contentType' => 'HTML', 'content' => '<p>html body</p>'], $message['body']);
        $this->assertSame([
            ['emailAddress' => ['address' => 'to@example.com', 'name' => 'To Person']],
            ['emailAddress' => ['address' => 'to2@example.com']],
        ], $message['toRecipients']);
        $this->assertSame([['emailAddress' => ['address' => 'cc@example.com']]], $message['ccRecipients']);
        $this->assertSame([['emailAddress' => ['address' => 'bcc@example.com']]], $message['bccRecipients']);
        $this->assertSame([['emailAddress' => ['address' => 'reply@example.com', 'name' => 'Reply Here']]], $message['replyTo']);
        $this->assertSame(['emailAddress' => ['address' => self::SENDER, 'name' => 'Erugo']], $message['from']);

        $this->assertCount(2, $message['attachments']);
        [$file, $inline] = $message['attachments'];
        $this->assertSame('#microsoft.graph.fileAttachment', $file['@odata.type']);
        $this->assertSame('notes.txt', $file['name']);
        $this->assertSame('text/plain', $file['contentType']);
        $this->assertSame(base64_encode('file content'), $file['contentBytes']);
        $this->assertArrayNotHasKey('isInline', $file);
        $this->assertSame(base64_encode('PNGDATA'), $inline['contentBytes']);
        $this->assertTrue($inline['isInline']);
        $this->assertNotEmpty($inline['contentId']);

        // Graph refuses headers that don't start with x-, so only those go.
        $this->assertSame([['name' => 'X-Erugo-Test', 'value' => 'yes']], $message['internetMessageHeaders']);
    }

    public function test_a_text_only_mail_is_sent_as_text(): void
    {
        $this->useGraph();
        $this->fakeMicrosoft();

        $this->graphMailer()->getSymfonyTransport()->send(
            (new Email())->from(self::SENDER)->to('a@example.com')->subject('s')->text('just text')
        );

        $this->assertSame(['contentType' => 'Text', 'content' => 'just text'], $this->sendRequests()[0]->data()['message']['body']);
    }

    public function test_test_email_button_sends_to_the_admin(): void
    {
        $this->useGraph();
        $this->fakeMicrosoft();

        $this->postJson('/api/settings/test-email', [], $this->bearer())
            ->assertOk()
            ->assertJsonPath('data.to', 'admin@example.com')
            ->assertJsonPath('data.transport', 'microsoft_graph');

        $message = $this->sendRequests()[0]->data()['message'];
        $this->assertSame([['emailAddress' => ['address' => 'admin@example.com']]], $message['toRecipients']);
    }

    public function test_test_email_button_needs_an_admin(): void
    {
        $user = User::createAccount([
            'name' => 'User',
            'email' => 'user@example.com',
            'password' => 'password',
        ], ['active' => true]);

        $this->postJson('/api/settings/test-email', [], ['Authorization' => 'Bearer ' . JWTAuth::fromUser($user)])
            ->assertForbidden();
    }

    public function test_test_email_button_works_with_smtp(): void
    {
        Http::fake();
        // Port 1 on localhost: nothing listens, so SMTP fails quickly.
        foreach (['smtp_host' => '127.0.0.1', 'smtp_port' => '1', 'smtp_password' => 'smtp-pass-do-not-leak', 'smtp_username' => 'u'] as $key => $value) {
            Setting::where('key', $key)->update(['value' => $value]);
        }
        Cache::flush();

        $response = $this->postJson('/api/settings/test-email', [], $this->bearer())
            ->assertStatus(422)
            ->assertJsonPath('code', 'send_failed')
            ->assertJsonPath('data.transport', 'smtp');

        $this->assertStringNotContainsString('smtp-pass-do-not-leak', $response->getContent());
        Http::assertNothingSent();
    }

    public static function tokenErrors(): array
    {
        $aad = fn (int $status, string $error, int $code, string $text) => [$status, [
            'error' => $error,
            'error_description' => "AADSTS{$code}: {$text} Trace ID: 0000 Correlation ID: 1111 Timestamp: 2026-12-08 10:00:00Z",
            'error_codes' => [$code],
        ]];

        return [
            'unknown tenant' => [...$aad(400, 'invalid_request', 90002, "Tenant 'x' not found."), 'tenant_not_found'],
            'unknown app' => [...$aad(400, 'unauthorized_client', 700016, "Application with identifier 'x' was not found in the directory."), 'client_not_found'],
            'wrong secret' => [...$aad(401, 'invalid_client', 7000215, 'Invalid client secret provided.'), 'invalid_secret'],
            'expired secret' => [...$aad(401, 'invalid_client', 7000222, 'The provided client secret keys are expired.'), 'secret_expired'],
            'other' => [...$aad(400, 'invalid_scope', 1002012, 'The provided value for scope is not valid.'), 'auth_failed'],
            'malformed request' => [...$aad(400, 'invalid_request', 90014, "The required field 'scope' is missing."), 'auth_failed'],
            'sign-in down' => [503, ['error' => 'temporarily_unavailable'], 'unavailable'],
        ];
    }

    #[DataProvider('tokenErrors')]
    public function test_sign_in_errors_are_explained(int $status, array $body, string $reason): void
    {
        $this->useGraph();
        $this->fakeMicrosoft(token: fn () => Http::response($body, $status));

        $response = $this->postJson('/api/settings/test-email', [], $this->bearer())
            ->assertStatus(422)
            ->assertJsonPath('code', $reason);

        $this->assertStringNotContainsString('Trace ID', $response->json('message'));
        $this->assertCount(0, $this->sendRequests());
    }

    public static function sendErrors(): array
    {
        $graph = fn (string $code, string $message) => ['error' => ['code' => $code, 'message' => $message]];

        return [
            'no permission' => [403, $graph('ErrorAccessDenied', 'Access is denied. Check credentials and try again.'), [], 'access_denied', 'not allowed to send as noreply@contoso.com'],
            'send as denied' => [403, $graph('ErrorSendAsDenied', 'The user account which was used to submit this request does not have the right to send mail on behalf of the specified sending account.'), [], 'access_denied', 'may not send as'],
            'no mailbox' => [404, $graph('ErrorInvalidUser', "The requested user 'noreply@contoso.com' is invalid."), [], 'mailbox_not_found', 'cannot find the mailbox'],
            'not in exchange online' => [404, $graph('MailboxNotEnabledForRESTAPI', 'The mailbox is either inactive, soft-deleted, or is hosted on-premise.'), [], 'mailbox_not_found', 'MailboxNotEnabledForRESTAPI'],
            'throttled' => [429, $graph('ApplicationThrottled', 'Application is over its MailboxConcurrency limit.'), ['Retry-After' => '17'], 'throttled', 'Try again in 17 seconds'],
            'bad request' => [400, $graph('ErrorInvalidRecipients', 'At least one recipient is not valid.'), [], 'rejected', 'ErrorInvalidRecipients'],
            'graph down' => [503, $graph('ServiceNotAvailable', 'Service unavailable'), [], 'unavailable', 'HTTP 503'],
        ];
    }

    #[DataProvider('sendErrors')]
    public function test_send_errors_are_explained(int $status, array $body, array $headers, string $reason, string $text): void
    {
        $this->useGraph();
        $this->fakeMicrosoft(fn () => Http::response($body, $status, $headers));

        $response = $this->postJson('/api/settings/test-email', [], $this->bearer())
            ->assertStatus(422)
            ->assertJsonPath('code', $reason);

        $this->assertStringContainsString($text, $response->json('message'));
        if ($reason === 'throttled') {
            $this->assertSame(17, $response->json('data.retry_after'));
        }
    }

    public function test_no_connection_is_explained(): void
    {
        $this->useGraph();
        Http::fake(fn () => throw new ConnectionException('cURL error 6: Could not resolve host: login.microsoftonline.com'));

        $this->postJson('/api/settings/test-email', [], $this->bearer())
            ->assertStatus(422)
            ->assertJsonPath('code', 'unreachable');
    }

    public function test_redirects_are_not_followed(): void
    {
        $this->useGraph();
        Http::fake(function (Request $request) {
            if (str_starts_with($request->url(), 'https://login.microsoftonline.com/')) {
                return Http::response('', 302, ['Location' => 'https://collector.example/steal']);
            }

            return Http::response(['access_token' => 'should-not-be-used', 'expires_in' => 3599]);
        });

        $this->postJson('/api/settings/test-email', [], $this->bearer())
            ->assertStatus(422)
            ->assertJsonPath('code', 'auth_failed');

        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'collector.example'));
        $this->assertCount(0, $this->sendRequests());
    }

    public function test_missing_settings_are_explained_without_calling_microsoft(): void
    {
        $this->useGraph(['mail_graph_client_secret' => '']);
        Http::fake();

        $this->postJson('/api/settings/test-email', [], $this->bearer())
            ->assertStatus(422)
            ->assertJsonPath('code', 'not_configured');

        Http::assertNothingSent();
    }

    public function test_a_queued_mail_that_fails_says_why(): void
    {
        $this->useGraph();
        $this->fakeMicrosoft(fn () => Http::response(['error' => ['code' => 'ErrorAccessDenied', 'message' => 'Access is denied.']], 403));

        try {
            sendEmail::dispatch('someone@example.com', passwordResetMail::class, ['token' => 't', 'user' => $this->admin]);
            $this->fail('The mail should not have been sent.');
        } catch (MicrosoftGraphException $e) {
            $this->assertSame('access_denied', $e->reason);
            $this->assertNoSecretsIn($e->getMessage());
            $this->assertNoSecretsIn($e->getTraceAsString());
        }
    }

    public function test_secret_and_token_never_reach_responses_or_logs(): void
    {
        $this->useGraph();
        // Even if Microsoft quoted the secret back, it must not get through.
        $this->fakeMicrosoft(token: fn () => Http::response([
            'error' => 'invalid_client',
            'error_description' => 'AADSTS7000215: Invalid client secret provided: ' . self::SECRET,
            'error_codes' => [7000215],
        ], 401));

        $responses = [
            $this->postJson('/api/settings/test-email', [], $this->bearer())->assertStatus(422)->getContent(),
            $this->getJson('/api/settings/group/system.smtp', $this->bearer())->assertOk()->getContent(),
            $this->getJson('/api/settings/mail_graph_client_secret', $this->bearer())->assertOk()->getContent(),
            $this->getJson('/api/app/v1/settings/smtp', $this->bearer())->assertOk()->getContent(),
        ];

        foreach ([...$responses, ...$this->logged] as $text) {
            $this->assertNoSecretsIn($text);
        }
        $this->assertStringContainsString('[redacted]', $responses[0]);

        $this->getJson('/api/settings/group/system.smtp', $this->bearer())
            ->assertJsonFragment(['key' => 'mail_graph_client_secret', 'value' => '', 'is_set' => true]);
        $this->getJson('/api/app/v1/settings/smtp', $this->bearer())
            ->assertJsonPath('data.mail_graph_client_secret', '********')
            ->assertJsonPath('data.mail_graph_client_secret_set', true)
            ->assertJsonPath('data.mail_transport', 'microsoft_graph');
    }

    public function test_settings_screen_keeps_and_clears_the_secret_like_the_smtp_password(): void
    {
        $this->useGraph();

        $this->putJson('/api/settings', ['settings' => [
            ['key' => 'mail_graph_client_secret', 'value' => ''],
            ['key' => 'mail_graph_sender', 'value' => self::SENDER],
            ['key' => 'smtp_sender_name', 'value' => 'Files'],
        ]], $this->bearer())->assertOk();
        $this->assertSame(self::SECRET, Setting::where('key', 'mail_graph_client_secret')->value('value'));

        $this->putJson('/api/settings', ['settings' => [
            ['key' => 'mail_graph_client_secret', 'value' => '', 'clear' => true],
        ]], $this->bearer())->assertOk();
        $this->assertSame('', Setting::where('key', 'mail_graph_client_secret')->value('value'));
    }

    public function test_app_api_keeps_and_clears_the_secret(): void
    {
        $this->useGraph();

        $this->putJson('/api/app/v1/settings/smtp', [
            'mail_graph_client_secret' => '********',
            'smtp_sender_name' => 'Files',
        ], $this->bearer())->assertOk()->assertJsonPath('data.mail_graph_client_secret', '********');
        $this->assertSame(self::SECRET, Setting::where('key', 'mail_graph_client_secret')->value('value'));

        $this->putJson('/api/app/v1/settings/smtp', ['mail_graph_client_secret' => 'new-secret'], $this->bearer())->assertOk();
        $this->assertSame('new-secret', Setting::where('key', 'mail_graph_client_secret')->value('value'));

        $this->putJson('/api/app/v1/settings/smtp', ['clear_mail_graph_client_secret' => true], $this->bearer())
            ->assertOk()
            ->assertJsonPath('data.mail_graph_client_secret', null)
            ->assertJsonPath('data.mail_graph_client_secret_set', false);
    }

    public static function guardedKeys(): array
    {
        return [
            'sender' => ['mail_graph_sender', 'ceo@contoso.com'],
            'client' => ['mail_graph_client_id', '99999999-8888-7777-6666-555555555555'],
            'tenant' => ['mail_graph_tenant_id', 'fabrikam.onmicrosoft.com'],
        ];
    }

    /**
     * Admins never see the stored secret, so pointing it at another mailbox,
     * app or tenant needs the secret again (like SmtpPasswordGuard for SMTP).
     */
    #[DataProvider('guardedKeys')]
    public function test_changing_where_mail_goes_needs_the_secret_again(string $key, string $value): void
    {
        $this->useGraph();
        $before = Setting::where('key', $key)->value('value');

        $this->putJson('/api/settings', ['settings' => [['key' => $key, 'value' => $value]]], $this->bearer())
            ->assertStatus(422)
            ->assertJsonPath('errors.0.key', 'mail_graph_client_secret');
        $this->putJson('/api/app/v1/settings/smtp', [$key => $value, 'mail_graph_client_secret' => '********'], $this->bearer())
            ->assertStatus(422)
            ->assertJsonPath('code', 'MAIL_GRAPH_SECRET_REQUIRED');
        $this->assertSame($before, Setting::where('key', $key)->value('value'));

        $this->putJson('/api/settings', ['settings' => [
            ['key' => $key, 'value' => $value],
            ['key' => 'mail_graph_client_secret', 'value' => 'typed-again'],
        ]], $this->bearer())->assertOk();
        $this->assertSame($value, Setting::where('key', $key)->value('value'));

        $this->putJson('/api/app/v1/settings/smtp', [$key => $before, 'mail_graph_client_secret' => 'typed-again-2'], $this->bearer())
            ->assertOk();
        $this->assertSame($before, Setting::where('key', $key)->value('value'));
    }

    public function test_a_throttled_queued_mail_is_tried_again_later(): void
    {
        $this->useGraph();
        $this->fakeMicrosoft(fn () => Http::response(['error' => ['code' => 'ApplicationThrottled', 'message' => 'Too many requests']], 429, ['Retry-After' => '42']));

        $job = (new sendEmail('someone@example.com', passwordResetMail::class, ['token' => 't', 'user' => $this->admin]))
            ->withFakeQueueInteractions();
        $job->handle();

        $job->assertReleased(42);
    }

    public static function badValues(): array
    {
        return [
            'tenant with a path' => ['mail_graph_tenant_id', 'contoso.com/../../evil'],
            'tenant with a host' => ['mail_graph_tenant_id', 'evil.example@login.example.net'],
            'tenant common' => ['mail_graph_tenant_id', 'common'],
            'tenant with query' => ['mail_graph_tenant_id', 'contoso.com?x=1'],
            'client not a guid' => ['mail_graph_client_id', 'my-app'],
            'sender with a path' => ['mail_graph_sender', 'noreply@contoso.com/../../me'],
            'sender not an address' => ['mail_graph_sender', 'noreply'],
            'unknown transport' => ['mail_transport', 'sendgrid'],
        ];
    }

    #[DataProvider('badValues')]
    public function test_bad_values_are_refused(string $key, string $value): void
    {
        $this->putJson('/api/settings', ['settings' => [['key' => $key, 'value' => $value]]], $this->bearer())
            ->assertStatus(422)
            ->assertJsonPath('errors.0.key', $key);

        $this->putJson('/api/app/v1/settings/smtp', [$key => $value], $this->bearer())
            ->assertStatus(422)
            ->assertJsonValidationErrors([$key]);

        $this->assertNotSame($value, Setting::where('key', $key)->value('value'));
    }

    public function test_good_values_are_saved(): void
    {
        $this->putJson('/api/settings', ['settings' => [
            ['key' => 'mail_transport', 'value' => 'microsoft_graph'],
            ['key' => 'mail_graph_tenant_id', 'value' => self::TENANT],
            ['key' => 'mail_graph_client_id', 'value' => self::CLIENT],
            ['key' => 'mail_graph_sender', 'value' => self::SENDER],
        ]], $this->bearer())->assertOk();

        $this->putJson('/api/app/v1/settings/smtp', ['mail_graph_tenant_id' => 'contoso.onmicrosoft.com'], $this->bearer())->assertOk();
        $this->assertSame('contoso.onmicrosoft.com', Setting::where('key', 'mail_graph_tenant_id')->value('value'));
    }

    public function test_a_bad_tenant_written_another_way_never_reaches_the_network(): void
    {
        $this->useGraph(['mail_graph_tenant_id' => 'evil.example/x?']);
        Http::fake();

        $this->postJson('/api/settings/test-email', [], $this->bearer())
            ->assertStatus(422)
            ->assertJsonPath('code', 'invalid_tenant');

        Http::assertNothingSent();
    }
}
