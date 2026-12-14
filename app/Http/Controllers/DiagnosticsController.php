<?php

namespace App\Http\Controllers;

use App\Models\AuthProvider;
use App\Models\File;
use App\Models\Setting;
use App\Models\Share;
use App\Models\User;
use App\Services\StorageEncryption;
use App\Settings\SettingAccess;
use App\Settings\SettingVisibility;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use ZipArchive;

/**
 * Builds a diagnostics zip for an admin to send to whoever is helping them.
 *
 * Based on the diagnostics bundle by RZA-SF (ErugoOSS/Erugo#279).
 *
 * The zip is meant to leave the server, so it holds counts and configuration
 * only: no user names or emails, no share names, and no credentials. Settings
 * and environment variables go in only when they are on a list of ones known
 * to be safe, so anything added later stays out until someone decides it can
 * go in. Email addresses and tokens are scrubbed from the log lines.
 *
 * The zip and its password go back in one JSON response. Nothing is kept on
 * the server afterwards.
 */
class DiagnosticsController extends Controller
{
    /** How many log lines to include, taken from the newest log files. */
    private const LOG_LINES = 1000;

    /**
     * Admin-only settings that are safe to include as they are. Public
     * settings are included anyway, since anyone can already read them.
     * Everything else only says whether it has a value.
     */
    private const SHAREABLE_ADMIN_SETTINGS = [
        'application_url',
        'trusted_proxies',
        'expiry_warning_days',
        'deletion_warning_days',
        'clean_files_after_days',
        'share_url_mode',
        'share_url_pattern',
        'smtp_port',
        'smtp_encryption',
        'emails_share_downloaded_enabled',
        'emails_share_expiry_warning_enabled',
        'emails_share_expired_warning_enabled',
        'emails_share_deletion_warning_enabled',
        'emails_share_deleted_enabled',
        'self_registration_allow_any_domain',
        'storage_encryption_enabled',
    ];

    /** Environment variables that are safe to include as they are. */
    private const SHAREABLE_ENV = [
        'APP_ENV',
        'APP_DEBUG',
        'APP_URL',
        'APP_VERSION',
        'APP_TIMEZONE',
        'APP_LOCALE',
        'LOG_CHANNEL',
        'LOG_STACK',
        'LOG_LEVEL',
        'LOG_DAILY_DAYS',
        'DB_CONNECTION',
        'CACHE_STORE',
        'QUEUE_CONNECTION',
        'SESSION_DRIVER',
        'FILESYSTEM_DISK',
        'MAIL_MAILER',
        'ERUGO_LIVESHARES',
        'ERUGO_APP_CALLBACK_SCHEMES',
        'PUID',
        'PGID',
        'TZ',
    ];

    public function generate()
    {
        $password = Str::upper(Str::random(6)) . '-' . Str::lower(Str::random(6)) . '-' . Str::upper(Str::random(6));
        $filename = 'erugo-diagnostics-' . now()->format('Y-m-d-His') . '.zip';
        $tmpPath = tempnam(sys_get_temp_dir(), 'erugo-diag-');

        try {
            $this->buildEncryptedZip($this->collect(), $tmpPath, $password);
            $zip = file_get_contents($tmpPath);
        } catch (\Throwable $e) {
            Log::error('Diagnostics bundle failed: ' . $e->getMessage());

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to create the diagnostics bundle',
            ], 500);
        } finally {
            @unlink($tmpPath);
        }

        Log::info('Diagnostics bundle created by user ' . auth()->id());

        return response()->json([
            'status' => 'success',
            'data' => [
                'filename' => $filename,
                'key' => $password,
                'zip' => base64_encode($zip),
            ],
        ]);
    }

    /**
     * @return array<string, string> file name in the zip => contents
     */
    private function collect(): array
    {
        return [
            'README.txt' => $this->readme(),
            'system.json' => $this->json($this->systemInfo()),
            'environment.json' => $this->json($this->environmentInfo()),
            'settings.json' => $this->json($this->settingsInfo()),
            'counts.json' => $this->json($this->counts()),
            'storage.json' => $this->json($this->storageInfo()),
            'queue.json' => $this->json($this->queueInfo()),
            'logs/erugo.log' => $this->recentLogs(),
        ];
    }

    private function readme(): string
    {
        $generated = now()->toIso8601String();
        $version = config('app.version', 'unknown');
        $lines = self::LOG_LINES;

        return <<<TXT
Erugo diagnostics bundle
========================
Created: {$generated}
Version: {$version}

The zip is encrypted with AES-256. Its password was shown once in Erugo when
the bundle was made. Send the password separately from the zip.

It contains no user names or email addresses, no share names, and no passwords
or keys. Settings and environment variables are only included when they are
known to be safe; the rest only say whether they have a value.

  system.json       Erugo, PHP and database versions, PHP limits
  environment.json  Selected environment variables
  settings.json     Erugo settings
  counts.json       How many users, shares, files and so on there are
  storage.json      Disk space and storage folder sizes
  queue.json        Queue driver, pending and failed jobs
  logs/erugo.log    The last {$lines} lines of the application log, with
                    email addresses and tokens replaced

TXT;
    }

    private function systemInfo(): array
    {
        // Reuse what the About page shows, then add what's useful for support
        $info = app(StatsController::class)->getSystemInfo()->getData(true)['data'] ?? [];
        unset($info['storage']);

        return array_merge($info, [
            // php_uname() with no argument includes the host name, so ask for
            // the kernel, release and machine type only
            'os' => trim(php_uname('s') . ' ' . php_uname('r') . ' ' . php_uname('m')),
            'php_sapi' => PHP_SAPI,
            'php_extensions' => get_loaded_extensions(),
            'php_ini' => [
                'memory_limit' => ini_get('memory_limit'),
                'max_execution_time' => ini_get('max_execution_time'),
                'max_input_time' => ini_get('max_input_time'),
                'upload_max_filesize' => ini_get('upload_max_filesize'),
                'post_max_size' => ini_get('post_max_size'),
            ],
            'uptime' => $this->uptime(),
            'generated_at' => now()->toIso8601String(),
        ]);
    }

    private function environmentInfo(): array
    {
        $env = [];
        foreach (self::SHAREABLE_ENV as $name) {
            $env[$name] = Env::get($name);
        }

        return [
            // When the config is cached, .env isn't read at runtime, so most of
            // these come out empty. The config section below is what the app
            // is actually using.
            'config_cached' => app()->configurationIsCached(),
            'environment' => $env,
            'config' => [
                'app.env' => config('app.env'),
                'app.debug' => config('app.debug'),
                'app.url' => config('app.url'),
                'app.timezone' => config('app.timezone'),
                'database.default' => config('database.default'),
                'cache.default' => config('cache.default'),
                'queue.default' => config('queue.default'),
                'session.driver' => config('session.driver'),
                'logging.default' => config('logging.default'),
            ],
        ];
    }

    private function settingsInfo(): array
    {
        $settings = [];
        foreach (Setting::orderBy('key')->get() as $setting) {
            $shareable = SettingAccess::visibility($setting->key) === SettingVisibility::Public
                || in_array($setting->key, self::SHAREABLE_ADMIN_SETTINGS, true);

            $settings[$setting->key] = $shareable
                ? $setting->value
                : ((string) $setting->value === '' ? '[withheld, empty]' : '[withheld, set]');
        }

        return ['settings' => $settings];
    }

    private function counts(): array
    {
        $counts = [
            'users' => [
                'total' => User::count(),
                'admins' => User::where('admin', true)->count(),
                'active' => User::where('active', true)->count(),
                'guests' => User::where('is_guest', true)->count(),
                'restricted' => User::where('is_restricted', true)->count(),
            ],
            'shares' => [
                'total' => Share::count(),
                'by_status' => Share::select('status', DB::raw('count(*) as count'))
                    ->groupBy('status')
                    ->pluck('count', 'status'),
            ],
            'files' => File::count(),
            'settings' => Setting::count(),
            // Which kinds of SSO are set up, not their details
            'auth_providers' => AuthProvider::select('provider_class', 'enabled')
                ->get()
                ->map(fn ($p) => ['class' => $p->provider_class, 'enabled' => $p->enabled]),
        ];

        if (Schema::hasTable('liveshares')) {
            $counts['liveshares'] = DB::table('liveshares')->count();
        }

        return $counts;
    }

    private function storageInfo(): array
    {
        $base = storage_path('app');
        $info = ['base_path' => $base, 'directories' => []];

        foreach (['shares', 'uploads', 'public', 'private'] as $dir) {
            $path = $base . DIRECTORY_SEPARATOR . $dir;
            if (is_dir($path)) {
                $info['directories'][$dir] = $this->dirStats($path);
            }
        }

        // Whether STORAGE_ENCRYPTION_KEY is set, never the key. It isn't in
        // SHAREABLE_ENV, so environment.json leaves it out too.
        $encryption = app(StorageEncryption::class);
        $info['encryption'] = [
            'key_configured' => $encryption->hasKey(),
            'enabled' => $encryption->isEnabled(),
            'misconfigured' => $encryption->isMisconfigured(),
        ];

        $total = @disk_total_space($base);
        $free = @disk_free_space($base);
        $info['disk'] = [
            'total_bytes' => $total ?: null,
            'free_bytes' => $free ?: null,
            'used_bytes' => ($total && $free !== false) ? $total - $free : null,
        ];

        return $info;
    }

    private function queueInfo(): array
    {
        $info = ['driver' => config('queue.default')];

        try {
            $info['pending_jobs'] = DB::table('jobs')->count();
        } catch (\Throwable) {
            $info['pending_jobs'] = null;
        }

        try {
            $info['failed_jobs'] = DB::table('failed_jobs')->count();
            // The first line of each error, scrubbed like the logs. The job
            // payloads are left out: they can hold names and email addresses.
            $info['recent_failures'] = DB::table('failed_jobs')
                ->orderByDesc('failed_at')
                ->limit(10)
                ->get(['queue', 'failed_at', 'exception'])
                ->map(fn ($job) => [
                    'queue' => $job->queue,
                    'failed_at' => $job->failed_at,
                    'error' => $this->scrub(Str::before((string) $job->exception, "\n")),
                ]);
        } catch (\Throwable) {
            $info['failed_jobs'] = null;
        }

        return $info;
    }

    /**
     * The last lines of the application log. The app logs to a new file each
     * day (erugo-YYYY-MM-DD.log), so this reads back through the newest files
     * until it has enough lines.
     */
    private function recentLogs(): string
    {
        $dir = storage_path('logs');
        $files = array_merge(
            glob($dir . '/erugo-*.log') ?: [],
            array_filter([$dir . '/erugo.log', $dir . '/laravel.log'], 'is_file')
        );

        if (!$files) {
            return "No application log files found in {$dir}\n";
        }

        usort($files, fn ($a, $b) => filemtime($b) <=> filemtime($a));

        $lines = [];
        foreach ($files as $file) {
            $need = self::LOG_LINES - count($lines);
            if ($need <= 0) {
                break;
            }
            $tail = $this->tail($file, $need);
            array_unshift($tail, '===== ' . basename($file) . ' =====');
            $lines = array_merge($tail, $lines);
        }

        return $this->scrub(implode("\n", $lines)) . "\n";
    }

    /**
     * Replace things in log text that could identify someone or let them in.
     */
    private function scrub(string $text): string
    {
        // A stored password could turn up in an error message word for word.
        $secrets = Setting::where('key', 'smtp_password')->pluck('value')
            ->filter(fn ($value) => strlen((string) $value) >= 4)
            ->all();
        $text = str_replace($secrets, '[secret]', $text);

        return preg_replace(
            [
                '/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/',
                '/eyJ[A-Za-z0-9_\-]+\.[A-Za-z0-9_\-]+\.[A-Za-z0-9_\-]+/',
                '/(Bearer\s+)\S+/i',
            ],
            ['[email]', '[token]', '$1[token]'],
            $text
        ) ?? $text;
    }

    /**
     * @return list<string> the last $count lines of a file
     */
    private function tail(string $path, int $count): array
    {
        $fp = @fopen($path, 'r');
        if (!$fp) {
            return [];
        }

        fseek($fp, 0, SEEK_END);
        $pos = ftell($fp);
        $buffer = '';

        // Read back in chunks until there are enough line breaks
        while ($pos > 0 && substr_count($buffer, "\n") <= $count) {
            $chunk = min($pos, 8192);
            $pos -= $chunk;
            fseek($fp, $pos);
            $buffer = fread($fp, $chunk) . $buffer;
        }
        fclose($fp);

        $lines = explode("\n", rtrim($buffer, "\n"));

        return array_slice($lines, -$count);
    }

    private function buildEncryptedZip(array $files, string $dest, string $password): void
    {
        $zip = new ZipArchive();
        $result = $zip->open($dest, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        if ($result !== true) {
            throw new \RuntimeException("ZipArchive::open failed with code {$result}");
        }

        $zip->setPassword($password);

        foreach ($files as $name => $content) {
            $zip->addFromString($name, $content);
            if (!$zip->setEncryptionName($name, ZipArchive::EM_AES_256)) {
                throw new \RuntimeException('This PHP build cannot write encrypted zips');
            }
        }

        if (!$zip->close()) {
            throw new \RuntimeException('ZipArchive::close failed');
        }
    }

    private function dirStats(string $path): array
    {
        $size = 0;
        $count = 0;

        try {
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($files as $file) {
                if ($file->isFile()) {
                    $size += $file->getSize();
                    $count++;
                }
            }
        } catch (\Throwable) {
            // A folder we can't read: report what we have
        }

        return ['size_bytes' => $size, 'file_count' => $count];
    }

    private function uptime(): ?string
    {
        if (!is_readable('/proc/uptime')) {
            return null;
        }

        $secs = (int) explode(' ', (string) file_get_contents('/proc/uptime'))[0];

        return sprintf('%dd %dh %dm', intdiv($secs, 86400), intdiv($secs % 86400, 3600), intdiv($secs % 3600, 60));
    }

    private function json(array $data): string
    {
        return json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    }
}
