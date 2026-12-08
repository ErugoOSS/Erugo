<?php

namespace App\Support;

/**
 * How Erugo sends email: through an SMTP server (the default, as Erugo has
 * always done) or through Microsoft 365 with the Microsoft Graph API, signed
 * in with an Entra app registration instead of a mailbox password.
 *
 * Another provider (for example Gmail) would get its own TRANSPORT_ value and
 * its own mail_<provider>_* settings next to these.
 */
final class MailTransport
{
    public const SETTING = 'mail_transport';

    public const SMTP = 'smtp';

    public const MICROSOFT_GRAPH = 'microsoft_graph';

    public const TRANSPORTS = [self::SMTP, self::MICROSOFT_GRAPH];

    public const GRAPH_TENANT_ID = 'mail_graph_tenant_id';

    public const GRAPH_CLIENT_ID = 'mail_graph_client_id';

    public const GRAPH_CLIENT_SECRET = 'mail_graph_client_secret';

    public const GRAPH_SENDER = 'mail_graph_sender';

    /**
     * Settings that decide where and as whom Microsoft 365 mail goes. Admins
     * never see the stored client secret, so changing one of these needs the
     * secret typed in again, like SmtpPasswordGuard does for the SMTP server:
     * otherwise an admin could, for example, point a tenant-wide app at
     * another mailbox and send as anyone without knowing the secret.
     */
    public const GRAPH_GUARDED_KEYS = [self::GRAPH_TENANT_ID, self::GRAPH_CLIENT_ID, self::GRAPH_SENDER];

    public const SECRET_REQUIRED_MESSAGE = 'Enter the client secret again to change the Microsoft 365 tenant ID, client ID or sender mailbox.';

    private const GUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    // A DNS name with at least one dot, such as contoso.onmicrosoft.com.
    private const DOMAIN = '/^(?=.{4,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$/i';

    /**
     * The tenant goes into the path of the sign-in URL, so only a tenant ID
     * (a GUID) or a domain name of the tenant is accepted. "common" and
     * "organizations" don't work for an app signing in as itself.
     */
    public static function isValidTenantId(?string $value): bool
    {
        $value = (string) $value;

        return preg_match(self::GUID, $value) === 1 || preg_match(self::DOMAIN, $value) === 1;
    }

    /** The Application (client) ID of the app registration. */
    public static function isValidClientId(?string $value): bool
    {
        return preg_match(self::GUID, (string) $value) === 1;
    }

    /** The mailbox Erugo sends as. It goes into the Graph URL. */
    public static function isValidSender(?string $value): bool
    {
        $value = (string) $value;

        return strlen($value) <= 254
            && filter_var($value, FILTER_VALIDATE_EMAIL) !== false
            && preg_match('/[\/\\\\?#%\s]/', $value) !== 1;
    }

    /**
     * Whether a save changes a guarded Microsoft 365 setting while a client
     * secret is stored and no new one (or a request to clear it) came along.
     * $changes is key => submitted value.
     */
    public static function needsClientSecret(array $changes, bool $secretGiven): bool
    {
        if ($secretGiven) {
            return false;
        }

        $stored = \App\Models\Setting::whereIn('key', [...self::GRAPH_GUARDED_KEYS, self::GRAPH_CLIENT_SECRET])
            ->pluck('value', 'key');

        if ((string) ($stored[self::GRAPH_CLIENT_SECRET] ?? '') === '') {
            return false;
        }

        foreach (self::GRAPH_GUARDED_KEYS as $key) {
            if (array_key_exists($key, $changes)
                && trim((string) $changes[$key]) !== trim((string) ($stored[$key] ?? ''))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check the mail settings in a save. $changes is key => submitted value.
     * Empty values are allowed (an admin can fill the fields in one by one),
     * so only something that is there and wrong is refused.
     *
     * @return array{key: string, message: string}|null
     */
    public static function validationError(array $changes): ?array
    {
        if (array_key_exists(self::SETTING, $changes)
            && !in_array($changes[self::SETTING], self::TRANSPORTS, true)) {
            return ['key' => self::SETTING, 'message' => 'Mail transport must be one of: ' . implode(', ', self::TRANSPORTS)];
        }

        $checks = [
            self::GRAPH_TENANT_ID => [self::isValidTenantId(...), 'The tenant ID must be a directory (tenant) ID or a domain name of the tenant, such as contoso.onmicrosoft.com.'],
            self::GRAPH_CLIENT_ID => [self::isValidClientId(...), 'The client ID must be the Application (client) ID of the app registration.'],
            self::GRAPH_SENDER => [self::isValidSender(...), 'The sender mailbox must be an email address.'],
        ];

        foreach ($checks as $key => [$check, $message]) {
            if (!array_key_exists($key, $changes)) {
                continue;
            }
            $value = trim((string) $changes[$key]);
            if ($value !== '' && $value !== 'null' && !$check($value)) {
                return ['key' => $key, 'message' => $message];
            }
        }

        return null;
    }
}
