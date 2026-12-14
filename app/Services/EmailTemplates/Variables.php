<?php

namespace App\Services\EmailTemplates;

use App\Services\SettingsService;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

/**
 * The sample is also the allow-list. Only leaf names here can be inserted.
 * Action credentials belong to the server-owned link, never the palette.
 */
class Variables
{
    private const TOKEN = '/\{\{[ \t]*([a-zA-Z_]\w*(?:\.\w+)*)[ \t]*\}\}/';

    public static function example(string $name): array
    {
        $user = ['id' => 42, 'name' => 'Alex Morgan', 'first_name' => 'Alex', 'email' => 'alex@example.com'];
        $recipient = ['name' => 'Jamie Chen', 'email' => 'jamie@example.com'];
        $share = [
            'name' => 'Summer collection', 'description' => 'Final photographs for the launch',
            'long_id' => 'example-share', 'file_count' => 3, 'size' => 2457600,
            'download_count' => 2, 'download_limit' => 10, 'id' => 17,
            'expires_at' => '2027-06-14 12:00:00', 'created_at' => '2027-06-07 12:00:00',
            'user' => $user,
        ];
        $names = ['recipient_name' => 'Jamie', 'sender_name' => 'Alex'];

        return match ($name) {
            'accountCreatedMail', 'passwordResetMail' => compact('user'),
            'emailVerificationMail' => ['code' => '482916', 'user' => $user],
            'shareCreatedMail' => $names + compact('recipient', 'share', 'user'),
            'shareDownloadedMail', 'shareDeletedWarningMail', 'shareExpiredWarningMail' => compact('share'),
            'shareExpiryWarningMail' => ['share_expires_in' => '2 days', 'share' => $share],
            'shareDeletionWarningMail' => [
                'deletes_in' => '2 days', 'deletion_date' => $share['expires_at'], 'share' => $share,
            ],
            'reverseShareInviteMail' => $names + [
                'invite' => [
                    'message' => 'Please upload your photographs here.',
                    'recipient_name' => $recipient['name'], 'recipient_email' => $recipient['email'],
                    'id' => 23, 'expires_at' => $share['expires_at'], 'user' => $user,
                ],
                'user' => $user, 'isExistingUser' => false,
            ],
            'liveshareInviteMail' => [
                'liveshareName' => 'Studio', 'inviterName' => 'Alex', 'role' => 'editor', 'inviter' => $user,
                'invite' => ['id' => 7, 'role' => 'editor', 'email' => $recipient['email'], 'expires_at' => $share['expires_at']],
            ],
            default => [],
        };
    }

    public static function globals(): array
    {
        return app(SettingsService::class)->getGlobalViewData();
    }

    public static function keys(string $name): array
    {
        return array_keys(Arr::dot(self::example($name) + ['settings' => self::globals()]));
    }

    public static function check(string $text, array $keys, string $field): void
    {
        // Even a single stray brace could combine with an adjacent token.
        $literal = preg_replace_callback(self::TOKEN, function ($match) use ($keys, $field) {
            if (!in_array($match[1], $keys, true)) {
                throw ValidationException::withMessages([$field => "Unknown variable: {$match[1]}"]);
            }
            return '';
        }, $text);

        if (strpbrk($literal, '{}') !== false) {
            throw ValidationException::withMessages([$field => 'Use only the variables listed for this email.']);
        }
    }

    public static function checkSubject(string $name, string $subject): void
    {
        self::check($subject, array_diff(self::keys($name), ['code']), 'subject');
    }

    public static function subject(string $name, string $subject, array $values): string
    {
        // Subjects are plain text. Never evaluate Twig or follow a user-supplied
        // path into a model. Keep unknown text in pre-existing subjects literal.
        if (str_contains($subject, '{{')) {
            $keys = array_diff(self::keys($name), ['code']);
            $values['settings'] ??= self::globals();
            $subject = preg_replace_callback(self::TOKEN, function ($match) use ($keys, $values) {
                if (!in_array($match[1], $keys, true)) {
                    return $match[0];
                }
                return (string) data_get($values, $match[1]);
            }, $subject);
        }

        return trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $subject));
    }
}
