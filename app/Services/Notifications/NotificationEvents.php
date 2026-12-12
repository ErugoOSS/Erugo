<?php

namespace App\Services\Notifications;

use App\Jobs\SendChannelNotification;
use App\Models\NotificationChannel;
use App\Models\ReverseShareInvite;
use App\Models\Share;
use App\Models\User;
use App\Services\SettingsService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The events notification channels can receive, and the one place they are
 * raised from.
 *
 * An event goes to every enabled channel of the share's owner that asked for
 * it, and to every enabled server-wide channel that asked for it. Each
 * channel gets its own queued job, so a slow or broken one holds nothing up.
 *
 * Nothing here throws. A notification that can't be sent must never fail the
 * upload or download that caused it.
 */
class NotificationEvents
{
    public const SHARE_CREATED = 'share.created';
    public const SHARE_DOWNLOADED = 'share.downloaded';
    public const REVERSE_SHARE_COMPLETED = 'reverse_share.completed';
    public const SHARE_EXPIRING = 'share.expiring';

    /** What a channel can subscribe to. */
    public const ALL = [
        self::SHARE_CREATED,
        self::SHARE_DOWNLOADED,
        self::REVERSE_SHARE_COMPLETED,
        self::SHARE_EXPIRING,
    ];

    /** Only sent by the "Send test" button. */
    public const TEST = 'test';

    public static function shareCreated(Share $share): void
    {
        self::raise(self::SHARE_CREATED, $share, fn () => [
            'title' => 'Share created',
            'body' => self::quoted($share) . ' was created',
            'tag' => 'package',
        ]);
    }

    /** Seconds between two "downloaded" notifications for the same share. */
    public const DOWNLOAD_INTERVAL = 60;

    public static function shareDownloaded(Share $share): void
    {
        // Downloads need no account and can be repeated as fast as the rate
        // limit allows. One notification a minute for a share keeps that
        // from filling the queue, which email shares. The next one carries
        // the up-to-date download count.
        try {
            if (!Cache::add('channel-download:' . $share->id, 1, self::DOWNLOAD_INTERVAL)) {
                return;
            }
        } catch (\Throwable $e) {
            Log::warning('Could not check the download notification interval: ' . $e->getMessage());
        }

        self::raise(self::SHARE_DOWNLOADED, $share, fn () => [
            'title' => 'Share downloaded',
            'body' => self::quoted($share) . ' was downloaded',
            'tag' => 'inbox_tray',
        ]);
    }

    /**
     * A guest finished uploading through a reverse share invite. This goes
     * to whoever sent the invite, who may not be the share's owner: someone
     * with an account of their own keeps the share they upload.
     */
    public static function reverseShareCompleted(Share $share, ReverseShareInvite $invite): void
    {
        $from = $invite->recipient_name ?: $invite->recipient_email ?: 'Your guest';

        self::raise(self::REVERSE_SHARE_COMPLETED, $share, fn () => [
            'title' => 'Files received',
            'body' => $from . ' uploaded ' . self::quoted($share),
            'tag' => 'white_check_mark',
        ], $invite->user, [
            'invite' => [
                'id' => $invite->id,
                'recipient_name' => $invite->recipient_name,
                'recipient_email' => $invite->recipient_email,
            ],
        ], true);
    }

    public static function shareExpiring(Share $share): void
    {
        self::raise(self::SHARE_EXPIRING, $share, fn () => [
            'title' => 'Share expiring soon',
            'body' => self::quoted($share) . ' expires on ' . $share->expires_at?->format('j M Y'),
            'tag' => 'hourglass_flowing_sand',
        ]);
    }

    /**
     * The message the "Send test" button sends. It has the same layout as a
     * real one, with a made-up share.
     *
     * @return array<string,mixed>
     */
    public static function testMessage(?User $user): array
    {
        return [
            'event' => self::TEST,
            'created_at' => now()->toIso8601String(),
            'data' => [
                'share' => [
                    'id' => 0,
                    'long_id' => 'test-share',
                    'name' => 'Test share',
                    'description' => null,
                    'url' => self::baseUrl() . '/shares/test-share',
                    'expires_at' => now()->addDays(7)->toIso8601String(),
                    'created_at' => now()->toIso8601String(),
                    'file_count' => 3,
                    'size' => 1048576,
                    'download_count' => 0,
                    'download_limit' => null,
                    'password_protected' => false,
                    'status' => 'ready',
                ],
                'user' => self::userData($user),
            ],
            'title' => 'Test notification',
            'body' => 'This is a test from Erugo. If you can read it, the channel works.',
            'url' => self::baseUrl(),
            'tag' => 'bell',
            'facts' => [],
        ];
    }

    /**
     * @param \Closure(): array{title:string,body:string,tag:string} $text
     * @param array<string,mixed> $extra Added to the event's data.
     * @param bool $ownerGiven True when $owner was passed in and should be used even if null.
     */
    private static function raise(string $event, Share $share, \Closure $text, ?User $owner = null, array $extra = [], bool $ownerGiven = false): void
    {
        try {
            // No channels at all is the usual case, so find that out first.
            if (!NotificationChannel::where('enabled', true)->exists()) {
                return;
            }

            if (!$ownerGiven) {
                $owner = self::ownerOf($share);
            }

            $channels = NotificationChannel::where('enabled', true)
                ->where(function ($query) use ($owner) {
                    $query->whereNull('user_id');
                    if ($owner) {
                        $query->orWhere('user_id', $owner->id);
                    }
                })
                ->get()
                ->filter(fn (NotificationChannel $channel) => $channel->subscribesTo($event));

            if ($owner && !NotificationChannel::userMayUseChannels($owner)) {
                $channels = $channels->filter(fn (NotificationChannel $channel) => $channel->isInstanceWide());
            }

            if ($channels->isEmpty()) {
                return;
            }

            $shareData = self::shareData($share);
            $message = [
                'event' => $event,
                'created_at' => now()->toIso8601String(),
                'data' => ['share' => $shareData, 'user' => self::userData($owner)] + $extra,
                'url' => $shareData['url'],
                'facts' => self::facts($share),
            ] + $text();

            foreach ($channels as $channel) {
                SendChannelNotification::dispatch($channel->id, $message, (string) Str::uuid());
            }
        } catch (\Throwable $e) {
            Log::warning('Could not queue notifications for ' . $event . ': ' . $e->getMessage());
        }
    }

    /**
     * Who a share belongs to. A share a guest uploaded through a reverse
     * share invite has no user of its own and belongs to whoever sent the
     * invite, the same as in My Shares.
     */
    private static function ownerOf(Share $share): ?User
    {
        return $share->user ?? $share->invite?->user;
    }

    /**
     * @return array<string,mixed>
     */
    private static function shareData(Share $share): array
    {
        return [
            'id' => $share->id,
            'long_id' => $share->long_id,
            'name' => $share->name,
            'description' => $share->description,
            'url' => self::baseUrl() . '/shares/' . $share->long_id,
            'expires_at' => $share->expires_at?->toIso8601String(),
            'created_at' => $share->created_at?->toIso8601String(),
            'file_count' => (int) $share->file_count,
            'size' => (int) $share->size,
            'download_count' => (int) $share->download_count,
            'download_limit' => $share->download_limit === null ? null : (int) $share->download_limit,
            // Whether there is a password, never the password or its hash.
            'password_protected' => !empty($share->password),
            'status' => $share->status,
        ];
    }

    /**
     * @return array{id:int,name:string,email:string}|null
     */
    private static function userData(?User $user): ?array
    {
        return $user ? ['id' => $user->id, 'name' => $user->name, 'email' => $user->email] : null;
    }

    /**
     * The few details shown under a message in Discord and Slack.
     *
     * @return list<array{0:string,1:string}>
     */
    private static function facts(Share $share): array
    {
        $facts = [
            ['Files', (string) (int) $share->file_count],
            ['Size', self::niceSize((int) $share->size)],
            ['Downloads', (string) (int) $share->download_count],
        ];
        if ($share->expires_at) {
            $facts[] = ['Expires', $share->expires_at->format('j M Y')];
        }

        return $facts;
    }

    private static function quoted(Share $share): string
    {
        $name = trim((string) $share->name) !== '' ? trim((string) $share->name) : (string) $share->long_id;

        return '“' . Str::limit($name, 120) . '”';
    }

    private static function baseUrl(): string
    {
        $url = app(SettingsService::class)->get('application_url');
        if (!is_string($url) || trim($url) === '') {
            $url = (string) config('app.url');
        }

        return rtrim(trim($url), '/');
    }

    private static function niceSize(int $bytes): string
    {
        $units = ['bytes', 'KB', 'MB', 'GB', 'TB'];
        $size = (float) $bytes;
        $unit = 0;
        while ($size >= 1024 && $unit < count($units) - 1) {
            $size /= 1024;
            $unit++;
        }

        return ($unit === 0 ? (string) $bytes : number_format($size, 1)) . ' ' . $units[$unit];
    }
}
