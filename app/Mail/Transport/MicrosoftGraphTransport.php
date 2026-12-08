<?php

namespace App\Mail\Transport;

use App\Support\MailTransport;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Crypt;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\MessageConverter;
use Symfony\Component\Mime\Part\DataPart;

/**
 * Sends mail through Microsoft 365 with the Microsoft Graph API
 * (POST /users/{sender}/sendMail), for tenants where SMTP AUTH with a
 * password is switched off.
 *
 * Erugo signs in as an Entra app registration with a client secret (OAuth2
 * client credentials). The access token is kept in the cache until shortly
 * before it expires, so a queue of mails needs one sign-in, not one each.
 *
 * Only login.microsoftonline.com and graph.microsoft.com are ever contacted,
 * and redirects are not followed: the client secret and the token can't be
 * sent anywhere else by changing a setting.
 *
 * Errors are thrown as MicrosoftGraphException with one of these reasons:
 * not_configured, invalid_tenant, tenant_not_found, client_not_found,
 * invalid_secret, secret_expired, auth_failed, access_denied,
 * mailbox_not_found, throttled, rejected, unavailable, unreachable.
 */
class MicrosoftGraphTransport extends AbstractTransport
{
    public const LOGIN_HOST = 'https://login.microsoftonline.com';

    public const GRAPH_HOST = 'https://graph.microsoft.com';

    /** Renew the token this many seconds before Microsoft says it expires. */
    private const TOKEN_MARGIN = 300;

    private const TIMEOUT = 30;

    private readonly string $clientSecret;

    public function __construct(
        private readonly string $tenantId,
        private readonly string $clientId,
        #[\SensitiveParameter] string $clientSecret,
        private readonly string $sender,
        private readonly HttpFactory $http,
        private readonly Cache $cache,
    ) {
        parent::__construct();
        $this->clientSecret = $clientSecret;
    }

    public function __toString(): string
    {
        return 'microsoft-graph';
    }

    /** Keep the secret out of dumps. */
    public function __debugInfo(): array
    {
        return ['tenantId' => $this->tenantId, 'clientId' => $this->clientId, 'sender' => $this->sender];
    }

    protected function doSend(SentMessage $message): void
    {
        $this->checkConfiguration();

        $email = MessageConverter::toEmail($message->getOriginalMessage());
        $payload = $this->payload($email, $message->getEnvelope()->getRecipients());

        $response = $this->postMail($payload, $this->token());

        // A token can stop working before it expires (the secret was replaced,
        // the app was disabled). Sign in again once before giving up.
        if ($response->status() === 401) {
            $this->cache->forget($this->cacheKey());
            $response = $this->postMail($payload, $this->token());
        }

        if ($response->status() !== 202) {
            throw $this->sendError($response);
        }
    }

    private function checkConfiguration(): void
    {
        if ($this->tenantId === '' || $this->clientId === '' || $this->clientSecret === '' || $this->sender === '') {
            throw new MicrosoftGraphException(
                'Microsoft 365 mail is not set up: the tenant ID, client ID, client secret and sender mailbox are all needed.',
                'not_configured'
            );
        }

        // The tenant goes into the sign-in URL and the sender into the Graph
        // URL. Both are checked when saved; check again in case they were
        // written some other way.
        if (!MailTransport::isValidTenantId($this->tenantId)) {
            throw new MicrosoftGraphException('The Microsoft 365 tenant ID is not a tenant ID or domain name.', 'invalid_tenant');
        }
        if (!MailTransport::isValidClientId($this->clientId)) {
            throw new MicrosoftGraphException('The Microsoft 365 client ID is not an application (client) ID.', 'client_not_found');
        }
        if (!MailTransport::isValidSender($this->sender)) {
            throw new MicrosoftGraphException('The Microsoft 365 sender mailbox is not an email address.', 'mailbox_not_found');
        }
    }

    /**
     * Graph's sendMail request for the message.
     *
     * @param  list<Address>  $envelopeRecipients
     */
    private function payload(Email $email, array $envelopeRecipients): array
    {
        $cc = $email->getCc();
        $bcc = $email->getBcc();
        $copied = array_map(fn (Address $a) => strtolower($a->getAddress()), [...$cc, ...$bcc]);

        // Everyone the envelope sends to who isn't a Cc or Bcc is a To, the
        // same as Symfony's own API transports do.
        $to = array_values(array_filter(
            $envelopeRecipients,
            fn (Address $a) => !in_array(strtolower($a->getAddress()), $copied, true)
        ));

        $message = [
            'subject' => (string) $email->getSubject(),
            'body' => $this->body($email),
            'toRecipients' => array_map($this->address(...), $to),
        ];

        if ($cc) {
            $message['ccRecipients'] = array_map($this->address(...), $cc);
        }
        if ($bcc) {
            $message['bccRecipients'] = array_map($this->address(...), $bcc);
        }
        if ($replyTo = $email->getReplyTo()) {
            $message['replyTo'] = array_map($this->address(...), $replyTo);
        }
        if ($from = $email->getFrom()) {
            // Graph takes one From. Sending as an address other than the
            // mailbox itself needs Send As rights on that address.
            $message['from'] = $this->address($from[0]);
        }
        if ($attachments = $this->attachments($email)) {
            $message['attachments'] = $attachments;
        }
        if ($headers = $this->customHeaders($email)) {
            $message['internetMessageHeaders'] = $headers;
        }

        return [
            'message' => $message,
            // A system mailbox doesn't need a copy of every notification.
            'saveToSentItems' => false,
        ];
    }

    /**
     * Graph's JSON message has a single body, HTML or text. Erugo's mails are
     * HTML; the text part, if a mail has one, is used only when there is no
     * HTML.
     */
    private function body(Email $email): array
    {
        $html = $email->getHtmlBody();
        if ($html !== null && $html !== '') {
            return ['contentType' => 'HTML', 'content' => is_resource($html) ? stream_get_contents($html) : (string) $html];
        }

        $text = $email->getTextBody();

        return ['contentType' => 'Text', 'content' => is_resource($text) ? stream_get_contents($text) : (string) $text];
    }

    private function address(Address $address): array
    {
        $data = ['address' => $address->getAddress()];
        if ($address->getName() !== '') {
            $data['name'] = $address->getName();
        }

        return ['emailAddress' => $data];
    }

    private function attachments(Email $email): array
    {
        $out = [];
        foreach ($email->getAttachments() as $part) {
            /** @var DataPart $part */
            $attachment = [
                '@odata.type' => '#microsoft.graph.fileAttachment',
                'name' => $part->getFilename() ?? 'attachment',
                'contentType' => $part->getMediaType() . '/' . $part->getMediaSubtype(),
                'contentBytes' => base64_encode($part->getBody()),
            ];
            if ($part->getDisposition() === 'inline') {
                $attachment['isInline'] = true;
                $attachment['contentId'] = $part->getContentId();
            }
            $out[] = $attachment;
        }

        return $out;
    }

    /**
     * Graph only takes custom headers whose names start with "x-" and refuses
     * the whole message otherwise, so only those are passed on.
     */
    private function customHeaders(Email $email): array
    {
        $out = [];
        foreach ($email->getHeaders()->all() as $name => $header) {
            if (!str_starts_with(strtolower($name), 'x-')) {
                continue;
            }
            $out[] = ['name' => $header->getName(), 'value' => $header->getBodyAsString()];
        }

        return $out;
    }

    private function postMail(array $payload, string $token): Response
    {
        try {
            return $this->http
                ->withToken($token)
                ->withoutRedirecting()
                ->acceptJson()
                ->timeout(self::TIMEOUT)
                ->post(self::GRAPH_HOST . '/v1.0/users/' . rawurlencode($this->sender) . '/sendMail', $payload);
        } catch (ConnectionException $e) {
            throw new MicrosoftGraphException(
                'Could not reach Microsoft Graph (graph.microsoft.com): ' . $this->redact($e->getMessage()),
                'unreachable'
            );
        }
    }

    /**
     * An access token for Graph, from the cache or from a new sign-in. The
     * cache key depends on the tenant, client and secret, so changing any of
     * them signs in again. The token is stored encrypted, as the cache may be
     * the database and end up in a backup.
     */
    private function token(): string
    {
        $key = $this->cacheKey();

        $cached = $this->cache->get($key);
        if (is_string($cached)) {
            try {
                return Crypt::decryptString($cached);
            } catch (\Throwable) {
                $this->cache->forget($key);
            }
        }

        try {
            $response = $this->http
                ->asForm()
                ->withoutRedirecting()
                ->acceptJson()
                ->timeout(self::TIMEOUT)
                ->post(self::LOGIN_HOST . '/' . rawurlencode($this->tenantId) . '/oauth2/v2.0/token', [
                    'client_id' => $this->clientId,
                    'client_secret' => $this->clientSecret,
                    'scope' => self::GRAPH_HOST . '/.default',
                    'grant_type' => 'client_credentials',
                ]);
        } catch (ConnectionException $e) {
            throw new MicrosoftGraphException(
                'Could not reach Microsoft sign-in (login.microsoftonline.com): ' . $this->redact($e->getMessage()),
                'unreachable'
            );
        }

        $token = $response->json('access_token');
        if (!$response->successful() || !is_string($token) || $token === '') {
            throw $this->tokenError($response);
        }

        $ttl = (int) $response->json('expires_in', 0) - self::TOKEN_MARGIN;
        if ($ttl > 0) {
            $this->cache->put($key, Crypt::encryptString($token), $ttl);
        }

        return $token;
    }

    private function cacheKey(): string
    {
        return 'mail-graph-token:' . hash('sha256', implode("\0", [$this->tenantId, $this->clientId, $this->clientSecret]));
    }

    /**
     * Turn a refused sign-in into something an admin can act on. Microsoft
     * sends AADSTS codes; the common ones each get their own reason.
     */
    private function tokenError(Response $response): MicrosoftGraphException
    {
        $description = (string) $response->json('error_description', '');
        $codes = array_map('intval', (array) $response->json('error_codes', []));
        $has = fn (int ...$wanted) => (bool) array_intersect($wanted, $codes)
            || (bool) array_filter($wanted, fn ($c) => str_contains($description, 'AADSTS' . $c . ':'));

        // Microsoft adds trace and correlation IDs and a timestamp; the first
        // sentence is the part that helps.
        $summary = trim(preg_split('/\r?\n|\s+Trace ID:/', $description)[0] ?? '');
        $summary = $this->redact($summary !== '' ? $summary : (string) $response->json('error', 'HTTP ' . $response->status()));

        if ($response->status() >= 500) {
            return new MicrosoftGraphException('Microsoft sign-in is not available right now (HTTP ' . $response->status() . '). Try again later.', 'unavailable');
        }
        if ($response->status() === 429) {
            return $this->throttled($response, 'Microsoft sign-in');
        }

        return match (true) {
            $has(90002, 900023, 90013, 90014) => new MicrosoftGraphException(
                'Microsoft 365 does not know this tenant. Check the tenant ID. (' . $summary . ')',
                'tenant_not_found'
            ),
            $has(700016) => new MicrosoftGraphException(
                'No app with this client ID exists in the tenant. Check the client ID (Application ID) and the tenant ID. (' . $summary . ')',
                'client_not_found'
            ),
            $has(7000222) => new MicrosoftGraphException(
                'The client secret has expired. Create a new one for the app registration and save it in Erugo. (' . $summary . ')',
                'secret_expired'
            ),
            $has(7000215) => new MicrosoftGraphException(
                'The client secret is wrong. Use the secret\'s Value, not its Secret ID. (' . $summary . ')',
                'invalid_secret'
            ),
            default => new MicrosoftGraphException('Microsoft 365 refused the sign-in: ' . $summary, 'auth_failed'),
        };
    }

    private function sendError(Response $response): MicrosoftGraphException
    {
        $status = $response->status();
        $code = (string) $response->json('error.code', '');
        $detail = $this->redact(trim($code . ': ' . (string) $response->json('error.message', ''), ': '));
        $detail = $detail !== '' ? ' (' . $detail . ')' : '';

        if ($status === 429) {
            return $this->throttled($response, 'Microsoft Graph');
        }
        if ($status === 401) {
            return new MicrosoftGraphException('Microsoft Graph did not accept the access token.' . $detail, 'auth_failed');
        }
        if ($status === 403 && $code === 'ErrorSendAsDenied') {
            return new MicrosoftGraphException(
                'The mailbox ' . $this->sender . ' may not send as the From address of this mail.' . $detail,
                'access_denied'
            );
        }
        if ($status === 403) {
            return new MicrosoftGraphException(
                'The app is not allowed to send as ' . $this->sender . '. Give it the Mail.Send permission for this mailbox (see the setup guide). '
                . 'Permission changes can take up to two hours to apply.' . $detail,
                'access_denied'
            );
        }
        if ($status === 404 || in_array($code, ['ErrorInvalidUser', 'MailboxNotEnabledForRESTAPI', 'ResourceNotFound'], true)) {
            return new MicrosoftGraphException(
                'Microsoft 365 cannot find the mailbox ' . $this->sender . '. It must be a user or shared mailbox in this tenant.' . $detail,
                'mailbox_not_found'
            );
        }
        if ($status >= 500) {
            return new MicrosoftGraphException('Microsoft Graph is not available right now (HTTP ' . $status . '). Try again later.' . $detail, 'unavailable');
        }

        return new MicrosoftGraphException('Microsoft Graph refused the mail (HTTP ' . $status . ').' . $detail, 'rejected');
    }

    private function throttled(Response $response, string $service): MicrosoftGraphException
    {
        $retryAfter = $response->header('Retry-After');
        $seconds = is_numeric($retryAfter) ? max(0, (int) $retryAfter) : null;

        return new MicrosoftGraphException(
            $service . ' is limiting requests from this app.'
                . ($seconds !== null ? ' Try again in ' . $seconds . ' seconds.' : ' Try again later.'),
            'throttled',
            $seconds
        );
    }

    /** Never let the secret end up in a message, log or failed job. */
    private function redact(string $text): string
    {
        return $this->clientSecret === '' ? $text : str_replace($this->clientSecret, '[redacted]', $text);
    }
}
