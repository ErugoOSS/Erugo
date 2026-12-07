<?php

namespace App\Services\Notifications;

/**
 * The kinds of notification channel and the settings each one takes.
 *
 * Each field has:
 *   kind      url, text or number
 *   required  must have a value
 *   secret    never sent back by the API. The form only learns whether one
 *             is saved, and leaving it blank on a save keeps the old value.
 *   sent      a secret that goes out with every request (a token, say). If
 *             the channel's address changes, it has to be typed in again.
 *   min, max  bounds for a number
 *   pattern   what a text value must match
 *   auth      which way of signing in the field belongs to, for a type that
 *             has more than one. The form asks which way to use and only
 *             shows that way's fields.
 *   advanced  a setting most channels leave alone. The form keeps these
 *             folded away until asked for.
 *   named     a number whose values each have a name in the translations
 *             ("High" for 4), so the form can offer a list instead of a box.
 */
class ChannelTypes
{
    public const TYPES = ['webhook', 'ntfy', 'gotify', 'discord', 'slack'];

    private const FIELDS = [
        'webhook' => [
            'url' => ['kind' => 'url', 'required' => true],
            // Used to sign each request. It never leaves the server.
            'secret' => ['kind' => 'text', 'secret' => true, 'advanced' => true],
            // Sent as the Authorization header, for receivers that want one.
            'authorization' => ['kind' => 'text', 'secret' => true, 'sent' => true, 'advanced' => true],
        ],
        'ntfy' => [
            'url' => ['kind' => 'url', 'required' => true],
            'topic' => ['kind' => 'text', 'required' => true, 'pattern' => '/^[A-Za-z0-9_-]{1,64}$/'],
            'token' => ['kind' => 'text', 'secret' => true, 'sent' => true, 'auth' => 'token', 'advanced' => true],
            'username' => ['kind' => 'text', 'auth' => 'password', 'advanced' => true],
            'password' => ['kind' => 'text', 'secret' => true, 'sent' => true, 'auth' => 'password', 'advanced' => true],
            'priority' => ['kind' => 'number', 'min' => 1, 'max' => 5, 'advanced' => true, 'named' => true],
        ],
        'gotify' => [
            'url' => ['kind' => 'url', 'required' => true],
            'token' => ['kind' => 'text', 'required' => true, 'secret' => true, 'sent' => true],
            'priority' => ['kind' => 'number', 'min' => 0, 'max' => 10, 'advanced' => true],
        ],
        // Anyone who has a Discord or Slack webhook URL can post with it, so
        // the whole URL is the secret.
        'discord' => [
            'url' => ['kind' => 'url', 'required' => true, 'secret' => true],
        ],
        'slack' => [
            'url' => ['kind' => 'url', 'required' => true, 'secret' => true],
        ],
    ];

    /**
     * The fields of a type, each with every key filled in.
     *
     * @return array<string, array{kind:string,required:bool,secret:bool,sent:bool,min:?int,max:?int,pattern:?string,auth:?string,advanced:bool,named:bool}>
     */
    public static function fields(string $type): array
    {
        $fields = [];
        foreach (self::FIELDS[$type] ?? [] as $name => $field) {
            $fields[$name] = $field + [
                'required' => false,
                'secret' => false,
                'sent' => false,
                'min' => null,
                'max' => null,
                'pattern' => null,
                'auth' => null,
                'advanced' => false,
                'named' => false,
            ];
        }

        return $fields;
    }

    /**
     * The types and their fields, for the form in the browser.
     *
     * @return list<array{type:string,fields:list<array<string,mixed>>}>
     */
    public static function describe(): array
    {
        $out = [];
        foreach (self::TYPES as $type) {
            $fields = [];
            foreach (self::fields($type) as $name => $field) {
                $fields[] = [
                    'name' => $name,
                    'kind' => $field['kind'],
                    'required' => $field['required'],
                    'secret' => $field['secret'],
                    'min' => $field['min'],
                    'max' => $field['max'],
                    'auth' => $field['auth'],
                    'advanced' => $field['advanced'],
                    'named' => $field['named'],
                ];
            }
            $out[] = ['type' => $type, 'fields' => $fields];
        }

        return $out;
    }

    /**
     * Work out the config to store from what was submitted.
     *
     * $existing is the channel's stored config when updating, null when
     * creating. $clear lists secrets the request asked to remove.
     *
     * Returns [config, errors]. errors is keyed by field name and empty when
     * the config is good.
     *
     * @param array<string,mixed> $input
     * @param array<string,mixed>|null $existing
     * @param list<string> $clear
     * @return array{0:array<string,mixed>,1:array<string,string>}
     */
    public static function buildConfig(string $type, array $input, ?array $existing, array $clear = []): array
    {
        $config = [];
        $errors = [];
        $given = [];

        foreach (self::fields($type) as $name => $field) {
            $value = $input[$name] ?? null;
            if (is_string($value)) {
                $value = trim($value);
            }
            $blank = $value === null || $value === '';

            if ($field['secret'] && $blank) {
                // Blank means "leave it", unless the request asked to clear it.
                if ($existing !== null && !in_array($name, $clear, true)) {
                    $value = $existing[$name] ?? null;
                    $blank = $value === null || $value === '';
                }
            } elseif ($field['secret']) {
                $given[$name] = true;
            }

            if ($blank) {
                if ($field['required']) {
                    $errors[$name] = 'This is required.';
                }
                continue;
            }

            if (!is_scalar($value)) {
                $errors[$name] = 'This is not valid.';
                continue;
            }

            if ($field['kind'] === 'number') {
                if (filter_var($value, FILTER_VALIDATE_INT) === false
                    || (int) $value < $field['min'] || (int) $value > $field['max']) {
                    $errors[$name] = 'Enter a number from ' . $field['min'] . ' to ' . $field['max'] . '.';
                    continue;
                }
                $config[$name] = (int) $value;
                continue;
            }

            $value = (string) $value;
            if (strlen($value) > 2000) {
                $errors[$name] = 'This is too long.';
                continue;
            }
            if ($field['kind'] === 'url' && AddressGuard::parse($value) === null) {
                $errors[$name] = 'Enter a full http or https address, without a username or password in it.';
                continue;
            }
            if ($field['pattern'] !== null && !preg_match($field['pattern'], $value)) {
                $errors[$name] = 'Use only letters, numbers, hyphens and underscores.';
                continue;
            }

            $config[$name] = $value;
        }

        // The same idea as SmtpPasswordGuard. Nobody is ever shown a stored
        // token, but if the address could be changed while keeping it, the
        // next notification would hand it to the new address.
        if ($existing !== null && !$errors && ($config['url'] ?? null) !== ($existing['url'] ?? null)) {
            foreach (self::fields($type) as $name => $field) {
                if ($field['sent'] && !empty($config[$name]) && empty($given[$name])) {
                    $errors[$name] = 'Enter this again to change the address.';
                }
            }
        }

        return [$config, $errors];
    }
}
