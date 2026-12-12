<?php

namespace App\Services\Notifications;

/**
 * Checks where a notification channel is about to make the server send a
 * request.
 *
 * Anyone with an account can set up a channel, so without this a user could
 * point one at localhost, the Docker network or a cloud metadata address and
 * use Erugo to reach things only the server can. Channels that aren't allowed
 * private addresses have their host looked up here, every address it has must
 * be a public one, and the request is then tied to those addresses (see
 * curlOptions()) so a second DNS answer can't send it somewhere else.
 */
class AddressGuard
{
    public const INVALID = 'invalid';
    public const UNRESOLVED = 'unresolved';
    public const BLOCKED = 'blocked';

    /**
     * Only this shape of URL is accepted: http or https, a plain host name or
     * IP, an optional port, then the path. No "user:pass@", backslashes or
     * spaces, which are what URL parsers disagree about. That matters because
     * the host checked here has to be the host curl connects to.
     */
    private const URL_PATTERN = '~^(https?)://(\[[0-9a-f:.]+\]|[a-z0-9](?:[a-z0-9._-]*[a-z0-9])?)(?::(\d{1,5}))?(?:[/?#][^\s\\\\\x00-\x1f\x7f]*)?$~i';

    /** Addresses that aren't on the public internet. */
    private const NOT_PUBLIC = [
        '0.0.0.0/8',        // "this network"
        '10.0.0.0/8',       // private
        '100.64.0.0/10',    // carrier-grade NAT, also Tailscale
        '127.0.0.0/8',      // loopback
        '169.254.0.0/16',   // link-local, cloud metadata
        '172.16.0.0/12',    // private
        '192.0.0.0/24',
        '192.0.2.0/24',     // documentation
        '192.88.99.0/24',
        '192.168.0.0/16',   // private
        '198.18.0.0/15',    // benchmarking
        '198.51.100.0/24',  // documentation
        '203.0.113.0/24',   // documentation
        '224.0.0.0/4',      // multicast
        '240.0.0.0/4',      // reserved, broadcast
        '::/128',
        '::1/128',          // loopback
        '100::/64',         // discard
        '2001::/32',        // Teredo
        '2001:2::/48',      // benchmarking
        '2001:10::/28',     // ORCHID
        '2001:20::/28',     // ORCHIDv2
        '2001:db8::/32',    // documentation
        '3fff::/20',        // documentation
        '2002::/16',        // 6to4
        'fc00::/7',         // unique local
        'fe80::/10',        // link-local
        'fec0::/10',        // site-local (old)
        'ff00::/8',         // multicast
    ];

    private const PUBLIC_IPV6 = '2000::/3';

    /** IPv6 ranges that carry an IPv4 address in their last four bytes. */
    private const WRAPS_IPV4 = [
        '::ffff:0:0/96',    // IPv4-mapped
        '::/96',            // IPv4-compatible (old)
        '64:ff9b::/96',     // NAT64
    ];

    /**
     * Tests swap this for a function that takes a host name and returns its
     * addresses, so they don't depend on real DNS.
     *
     * @var (callable(string): list<string>)|null
     */
    public static $resolver = null;

    /**
     * Split a URL into scheme, host and port, or null if it isn't one we
     * accept. An IPv6 host comes back without its brackets.
     *
     * @return array{scheme:string,host:string,port:int}|null
     */
    public static function parse(string $url): ?array
    {
        if (strlen($url) > 2000 || !preg_match(self::URL_PATTERN, $url, $m)) {
            return null;
        }

        $scheme = strtolower($m[1]);
        $host = strtolower(trim($m[2], '[]'));
        $port = isset($m[3]) && $m[3] !== '' ? (int) $m[3] : ($scheme === 'https' ? 443 : 80);
        if ($port < 1 || $port > 65535) {
            return null;
        }

        if (str_contains($host, ':')) {
            if (!filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
                return null;
            }
        } elseif (!filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            // "2130706433", "0x7f.1" and "127.1" are all 127.0.0.1 to curl.
            // A host whose last part is a number is an IP address, and only
            // the usual four-part form is accepted.
            $labels = explode('.', rtrim($host, '.'));
            if (preg_match('/^(\d+|0x[0-9a-f]*)$/', end($labels))) {
                return null;
            }
        }

        return ['scheme' => $scheme, 'host' => $host, 'port' => $port];
    }

    /**
     * Decide whether a request to $url may be sent.
     *
     * Returns ['ok' => true, 'curl' => [...]] with the curl options to send
     * it with, or ['ok' => false, 'reason' => INVALID|UNRESOLVED|BLOCKED].
     *
     * With $allowPrivate the URL only has to be well formed: the host isn't
     * looked up, so names that only the server's own network knows work.
     *
     * @return array{ok:bool,reason?:string,curl?:array<int,mixed>}
     */
    public static function check(string $url, bool $allowPrivate): array
    {
        $parts = self::parse($url);
        if ($parts === null) {
            return ['ok' => false, 'reason' => self::INVALID];
        }

        if ($allowPrivate) {
            return ['ok' => true, 'curl' => []];
        }

        $host = $parts['host'];
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return self::isPublic($host)
                ? ['ok' => true, 'curl' => []]
                : ['ok' => false, 'reason' => self::BLOCKED];
        }

        $addresses = self::resolve($host);
        if ($addresses === []) {
            return ['ok' => false, 'reason' => self::UNRESOLVED];
        }

        // One private address among public ones is enough to refuse: which
        // one gets used would otherwise be down to luck.
        foreach ($addresses as $address) {
            if (!self::isPublic($address)) {
                return ['ok' => false, 'reason' => self::BLOCKED];
            }
        }

        return ['ok' => true, 'curl' => self::curlOptions($host, $parts['port'], $addresses)];
    }

    /**
     * Make curl connect to the addresses that were just checked instead of
     * looking the name up again. Without this, a DNS server could answer
     * with a public address for the check and a private one for the request.
     *
     * @param list<string> $addresses
     * @return array<int,mixed>
     */
    public static function curlOptions(string $host, int $port, array $addresses): array
    {
        return [
            CURLOPT_RESOLVE => [$host . ':' . $port . ':' . implode(',', $addresses)],
        ];
    }

    /**
     * Every address a host name has. Empty if it doesn't resolve.
     *
     * @return list<string>
     */
    public static function resolve(string $host): array
    {
        if (self::$resolver !== null) {
            return array_values((self::$resolver)($host));
        }

        // gethostbynamel reads /etc/hosts as well as DNS, but only knows IPv4.
        $addresses = @gethostbynamel($host) ?: [];
        foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $record) {
            if (!empty($record['ipv6'])) {
                $addresses[] = $record['ipv6'];
            }
        }

        return array_values(array_unique(array_filter(
            $addresses,
            static fn ($address) => filter_var($address, FILTER_VALIDATE_IP) !== false
        )));
    }

    /** True for an address on the public internet. Anything unreadable is not. */
    public static function isPublic(string $ip): bool
    {
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return false;
        }

        if (strlen($packed) === 16) {
            foreach (self::WRAPS_IPV4 as $range) {
                if (self::inRange($packed, $range)) {
                    // ::1 and :: sit inside ::/96 and are caught here too.
                    return self::isPublic(inet_ntop(substr($packed, 12)));
                }
            }
        }

        // Public IPv6 addresses are all handed out from 2000::/3. Anything
        // outside it is refused without needing to be on the list below,
        // which covers ranges such as 64:ff9b:1::/48 (NAT64 for local use)
        // and ::ffff:0:0:0/96 that can lead to an IPv4 address inside the
        // network.
        if (strlen($packed) === 16 && !self::inRange($packed, self::PUBLIC_IPV6)) {
            return false;
        }

        foreach (self::NOT_PUBLIC as $range) {
            if (self::inRange($packed, $range)) {
                return false;
            }
        }

        return true;
    }

    private static function inRange(string $packed, string $cidr): bool
    {
        [$network, $bits] = explode('/', $cidr);
        $network = inet_pton($network);
        if (strlen($network) !== strlen($packed)) {
            return false;
        }

        $bits = (int) $bits;
        $whole = intdiv($bits, 8);
        if (substr($packed, 0, $whole) !== substr($network, 0, $whole)) {
            return false;
        }

        $rest = $bits % 8;
        if ($rest === 0) {
            return true;
        }
        $mask = 0xFF << (8 - $rest) & 0xFF;

        return (ord($packed[$whole]) & $mask) === (ord($network[$whole]) & $mask);
    }
}
