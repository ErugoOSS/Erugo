<?php

namespace App\Services\Notifications;

use App\Models\NotificationChannel;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Sends one message to one channel and writes down how it went.
 */
class ChannelSender
{
    private const TIMEOUT = 10;

    /**
     * Failed sends in a row before a channel is disabled. A job tries three
     * times, so this is five events nobody received.
     */
    public const MAX_FAILURES = 15;

    public const DISABLED_ERROR = 'Disabled after repeated failures. Check the settings and enable it again.';

    private const COLOURS = [
        NotificationEvents::SHARE_CREATED => 0x4F9DDE,
        NotificationEvents::SHARE_DOWNLOADED => 0x3FB27F,
        NotificationEvents::REVERSE_SHARE_COMPLETED => 0x8E6FD8,
        NotificationEvents::SHARE_EXPIRING => 0xE0A030,
    ];

    /**
     * Send $message (see NotificationEvents) to the channel.
     *
     * Returns ['ok' => bool, 'error' => ?string, 'retry' => bool]. retry is
     * true when trying again later could work: the server didn't answer, or
     * answered with a 5xx or "slow down".
     *
     * @param array<string,mixed> $message
     * @return array{ok:bool,error:?string,retry:bool}
     */
    public function send(NotificationChannel $channel, array $message, string $deliveryId): array
    {
        $result = $this->attempt($channel, $message, $deliveryId);

        $changes = [
            'last_status' => $result['ok'] ? 'ok' : 'failed',
            'last_error' => $result['ok'] ? null : Str::limit((string) $result['error'], 250, ''),
            'last_sent_at' => now(),
        ];

        // A channel that never answers costs the queue worker ten seconds a
        // try, and that worker also sends email. After enough failures in a
        // row the channel is disabled until its owner looks at it.
        if ($this->failuresInARow($channel, $result['ok']) >= self::MAX_FAILURES) {
            $changes['enabled'] = false;
            $changes['last_error'] = self::DISABLED_ERROR;
            $result['retry'] = false;
            Cache::forget($this->failuresKey($channel));
        }

        $channel->forceFill($changes)->saveQuietly();

        return $result;
    }

    private function failuresKey(NotificationChannel $channel): string
    {
        return 'channel-failures:' . $channel->id;
    }

    private function failuresInARow(NotificationChannel $channel, bool $ok): int
    {
        try {
            $key = $this->failuresKey($channel);
            if ($ok) {
                Cache::forget($key);

                return 0;
            }

            Cache::add($key, 0, now()->addDay());

            return (int) Cache::increment($key);
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * An exception's message, without the address it was sent to. The HTTP
     * client adds " for <url>" to its errors, and for Discord and Slack the
     * URL is the secret.
     */
    private function withoutAddress(string $error, string $url): string
    {
        if ($url !== '') {
            $error = str_replace($url, '', $error);
        }

        return trim(preg_replace('~\s*(for\s+)?https?://\S+~i', '', $error) ?? '');
    }

    /**
     * Send without writing the result down. For a channel that isn't saved,
     * such as a test of what is in the form.
     *
     * @param array<string,mixed> $message
     * @return array{ok:bool,error:?string,retry:bool}
     */
    public function sendOnce(NotificationChannel $channel, array $message, string $deliveryId): array
    {
        return $this->attempt($channel, $message, $deliveryId);
    }

    /**
     * @return array{ok:bool,error:?string,retry:bool}
     */
    private function attempt(NotificationChannel $channel, array $message, string $deliveryId): array
    {
        // Only admins get the detail of what went wrong. For anyone else the
        // response could be from something inside the network that they have
        // no business reading, so they get the status and nothing more.
        $detailed = $channel->isAdminManaged();
        $url = '';

        try {
            $request = $this->build($channel, $message, $deliveryId);

            // Checked on every send, not just when the channel was saved: DNS
            // can change, and so can the setting that allows private addresses.
            $url = $request['url'];
            $check = AddressGuard::check($request['url'], $channel->mayTargetPrivateAddresses());
            if (!$check['ok']) {
                return ['ok' => false, 'retry' => false, 'error' => match ($check['reason']) {
                    AddressGuard::BLOCKED => 'Blocked address',
                    AddressGuard::UNRESOLVED => 'Could not find that host',
                    default => 'Invalid address',
                }];
            }

            $options = ['allow_redirects' => false];
            if ($check['curl'] !== []) {
                $options['curl'] = $check['curl'];
            }

            // Redirects stay off. A public address that answers "go to
            // http://localhost/" would otherwise get round the check above.
            $response = Http::withHeaders($request['headers'])
                ->withUserAgent('Erugo-Webhook')
                ->timeout(self::TIMEOUT)
                ->connectTimeout(5)
                ->withOptions($options)
                ->withBody($request['body'], 'application/json')
                ->post($request['url']);

            if ($response->successful()) {
                return ['ok' => true, 'error' => null, 'retry' => false];
            }

            $status = $response->status();
            $error = 'HTTP ' . $status;
            if ($detailed) {
                $body = trim(preg_replace('/\s+/', ' ', strip_tags(substr($response->body(), 0, 1000))) ?? '');
                if ($body !== '') {
                    $error .= ': ' . Str::limit($body, 180);
                }
            }

            return ['ok' => false, 'error' => $error, 'retry' => $status >= 500 || $status === 429 || $status === 408];
        } catch (ConnectionException $e) {
            return [
                'ok' => false,
                'error' => 'Connection failed' . ($detailed ? ': ' . Str::limit($this->withoutAddress($e->getMessage(), $url), 180) : ''),
                'retry' => true,
            ];
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'error' => 'Could not send' . ($detailed ? ': ' . Str::limit($this->withoutAddress($e->getMessage(), $url), 180) : ''),
                'retry' => false,
            ];
        }
    }

    /**
     * The request for this type of channel.
     *
     * @return array{url:string,headers:array<string,string>,body:string}
     */
    private function build(NotificationChannel $channel, array $message, string $deliveryId): array
    {
        $config = $channel->config ?? [];
        $url = (string) ($config['url'] ?? '');

        return match ($channel->type) {
            'webhook' => $this->webhook($config, $message, $deliveryId),
            'ntfy' => [
                // ntfy takes a JSON message at the server's root, with the
                // topic in the body. That way titles can hold any character,
                // which HTTP headers can't.
                'url' => rtrim($url, '/') . '/',
                'headers' => $this->ntfyAuth($config),
                'body' => $this->json(array_filter([
                    'topic' => $config['topic'] ?? '',
                    'title' => $message['title'],
                    'message' => $message['body'],
                    'click' => $message['url'] ?? null,
                    'tags' => [$message['tag'] ?? 'bell'],
                    'priority' => $config['priority'] ?? null,
                ], static fn ($value) => $value !== null)),
            ],
            'gotify' => [
                'url' => rtrim($url, '/') . '/message',
                'headers' => ['X-Gotify-Key' => (string) ($config['token'] ?? '')],
                'body' => $this->json([
                    'title' => $message['title'],
                    'message' => $message['body'],
                    'priority' => (int) ($config['priority'] ?? 5),
                    'extras' => empty($message['url']) ? new \stdClass() : [
                        'client::notification' => ['click' => ['url' => $message['url']]],
                    ],
                ]),
            ],
            'discord' => [
                'url' => $url,
                'headers' => [],
                'body' => $this->json([
                    'username' => 'Erugo',
                    // A share's name is typed by whoever made it, and that
                    // can be a guest. It must not be able to ping @everyone.
                    'allowed_mentions' => ['parse' => []],
                    'embeds' => [array_filter([
                        'title' => Str::limit($this->noLinks($message['title']), 250),
                        'description' => Str::limit($this->noLinks($message['body']), 2000),
                        'url' => $message['url'] ?? null,
                        'color' => self::COLOURS[$message['event']] ?? 0x808080,
                        'timestamp' => $message['created_at'],
                        'fields' => array_map(
                            fn (array $fact) => ['name' => $fact[0], 'value' => $this->noLinks((string) $fact[1]), 'inline' => true],
                            $message['facts'] ?? []
                        ),
                    ], static fn ($value) => $value !== null && $value !== [])],
                ]),
            ],
            'slack' => [
                'url' => $url,
                'headers' => [],
                'body' => $this->json($this->slack($message)),
            ],
            default => throw new \InvalidArgumentException('Unknown channel type'),
        };
    }

    /**
     * @return array{url:string,headers:array<string,string>,body:string}
     */
    private function webhook(array $config, array $message, string $deliveryId): array
    {
        $body = $this->json([
            'id' => $deliveryId,
            'event' => $message['event'],
            'created_at' => $message['created_at'],
            'data' => $message['data'],
        ]);

        $timestamp = (string) time();
        $headers = [
            'X-Erugo-Event' => $message['event'],
            'X-Erugo-Delivery' => $deliveryId,
            'X-Erugo-Timestamp' => $timestamp,
        ];

        // The timestamp is signed along with the body, so a receiver can
        // refuse an old request that someone captured and sent again.
        if (!empty($config['secret'])) {
            $headers['X-Erugo-Signature'] = 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $body, (string) $config['secret']);
        }
        if (!empty($config['authorization'])) {
            $headers['Authorization'] = (string) $config['authorization'];
        }

        return ['url' => (string) ($config['url'] ?? ''), 'headers' => $headers, 'body' => $body];
    }

    /**
     * @return array<string,string>
     */
    private function ntfyAuth(array $config): array
    {
        if (!empty($config['token'])) {
            return ['Authorization' => 'Bearer ' . $config['token']];
        }
        if (!empty($config['username'])) {
            return ['Authorization' => 'Basic ' . base64_encode($config['username'] . ':' . ($config['password'] ?? ''))];
        }

        return [];
    }

    /**
     * A Slack message. The text is the whole message on its own, because
     * that is all Mattermost and Slack's own notifications show. The blocks
     * are the nicer layout for Slack itself.
     *
     * @return array<string,mixed>
     */
    private function slack(array $message): array
    {
        $title = '*' . $this->slackEscape($message['title']) . '*';
        $body = $this->slackEscape($message['body']);
        $link = empty($message['url']) ? '' : '<' . $message['url'] . '|Open in Erugo>';

        $blocks = [[
            'type' => 'section',
            'text' => ['type' => 'mrkdwn', 'text' => trim($title . "\n" . $body . "\n" . $link)],
        ]];

        $facts = array_map(
            fn (array $fact) => $this->slackEscape($fact[0] . ': ' . $fact[1]),
            $message['facts'] ?? []
        );
        if ($facts) {
            $blocks[] = [
                'type' => 'context',
                'elements' => [['type' => 'mrkdwn', 'text' => implode('  ·  ', $facts)]],
            ];
        }

        return [
            'text' => trim($title . "\n" . $body . "\n" . $link),
            'blocks' => $blocks,
        ];
    }

    /**
     * Slack reads <...> as links and mentions, so a share's name can't be
     * allowed to contain them. Mattermost takes the same message and also
     * reads a bare @channel or @all as a mention, and [text](url) as a link.
     */
    private function slackEscape(string $text): string
    {
        $text = str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $text);

        return str_replace('@', "@\u{200B}", $this->noLinks($text));
    }

    /**
     * Stops [text](url) in a share's name from showing as a link that says
     * one thing and goes somewhere else. An invisible space between the two
     * halves is enough, and leaves the name reading the same.
     */
    private function noLinks(string $text): string
    {
        return str_replace('](', "]\u{200B}(", $text);
    }

    private function json(array $data): string
    {
        return json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
