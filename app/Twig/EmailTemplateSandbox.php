<?php

namespace App\Twig;

use Twig\Extension\SandboxExtension;
use Twig\Sandbox\SecurityPolicy;
use Twig\Sandbox\SourcePolicyInterface;
use Twig\Source;

/**
 * Email templates edited by admins are saved as Twig files under
 * storage/templates and rendered by the same Twig as everything else. Without
 * a sandbox, anything an admin typed ran as Twig code on the server:
 * {{ config('app.key') }} printed the app key, and filters like map could
 * call PHP functions.
 *
 * This sandboxes every template loaded from storage/templates. Those
 * templates can only use the tags, filters and functions listed here, and
 * can't call methods on objects. Reading values like {{ share.name }} still
 * works. The built-in templates in resources/views aren't sandboxed.
 */
class EmailTemplateSandbox implements SourcePolicyInterface
{
    public const TAGS = ['extends', 'block', 'if', 'for', 'set', 'apply'];

    public const FILTERS = [
        'escape', 'e', 'default', 'upper', 'lower', 'capitalize', 'title', 'trim',
        'length', 'date', 'format', 'nl2br', 'join', 'number_format', 'url_encode',
        'replace', 'first', 'last', 'striptags', 'abs', 'round', 'raw', 'spaceless',
    ];

    public const FUNCTIONS = ['block', 'date', 'range', 'min', 'max', 'cycle'];

    /**
     * Fields a template may print from the objects the mails pass in. Only
     * these: a model also holds things like password hashes.
     */
    public const PROPERTIES = [
        \App\Models\User::class => ['id', 'name', 'first_name', 'email'],
        \App\Models\Share::class => [
            'id', 'name', 'long_id', 'description', 'download_count', 'download_limit',
            'file_count', 'size', 'expires_at', 'created_at', 'user',
        ],
        \App\Models\ReverseShareInvite::class => [
            'id', 'message', 'recipient_name', 'recipient_email', 'expires_at', 'user',
        ],
        \App\Models\LiveshareInvite::class => ['id', 'email', 'role', 'expires_at'],
        \App\Models\ShareRecipient::class => ['email', 'name'],
    ];

    /**
     * Methods a template may call. Only enough to print dates.
     */
    public const METHODS = [
        \Carbon\CarbonInterface::class => ['__tostring', 'format', 'diffforhumans', 'totimestring', 'todatestring'],
    ];

    /**
     * The sandbox extension. SandboxExtension is final, so it's built here
     * and listed in config/twigbridge.php as [EmailTemplateSandbox::class, 'make'].
     */
    public static function make(): SandboxExtension
    {
        return new SandboxExtension(
            new SecurityPolicy(self::TAGS, self::FILTERS, self::METHODS, self::PROPERTIES, self::FUNCTIONS),
            false,
            new self()
        );
    }

    public function enableSandbox(Source $source): bool
    {
        return self::isAdminTemplate($source->getPath());
    }

    public static function isAdminTemplate(?string $path): bool
    {
        if (!$path) {
            return false;
        }

        $root = realpath(storage_path('templates'));
        $real = realpath($path);

        if ($root === false || $real === false) {
            // A template that can't be resolved is treated as untrusted if it
            // even looks like it lives under storage/templates.
            return str_contains(str_replace('\\', '/', $path), '/storage/templates/');
        }

        return str_starts_with($real, $root . DIRECTORY_SEPARATOR);
    }
}
