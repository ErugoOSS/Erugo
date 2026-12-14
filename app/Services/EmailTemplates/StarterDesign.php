<?php

namespace App\Services\EmailTemplates;

/** Editable starting points for the bundled emails. Never parse custom HTML into lossy blocks. */
class StarterDesign
{
    public static function make(string $name, array $original): array
    {
        $greeting = match ($name) {
            'shareCreatedMail', 'reverseShareInviteMail' => 'Hi {{ recipient_name }},',
            'accountCreatedMail', 'passwordResetMail', 'emailVerificationMail' => 'Hi {{ user.name }},',
            'liveshareInviteMail' => 'Hi there,',
            'shareDownloadedMail' => 'Hi {{ share.user.name }},',
            default => 'Hi {{ share.user.first_name }},',
        };

        $downloads = [
            self::text('The share has been downloaded once.', 'once'),
            self::text('The share has been downloaded {{ share.download_count }} times.', 'many'),
            self::text("The share wasn't downloaded.", 'none'),
        ];
        $body = match ($name) {
            'accountCreatedMail' => [
                self::text("We've created an account for you on {{ settings.application_name }}."),
                self::text('Please set your password to get started.'),
            ],
            'passwordResetMail' => [
                self::text("We've received a request to reset your password."),
                self::text('Use the link below to reset your password and get back into your account.'),
                ['type' => 'note', 'text' => "Didn't request a password reset? Ignore this email."],
            ],
            'emailVerificationMail' => [
                self::text('Thanks for creating an account on {{ settings.application_name }}.'),
                self::text('Please enter the following verification code to activate your account:'),
                ['type' => 'code'],
                ['type' => 'note', 'align' => 'center', 'text' => 'This code will expire in 15 minutes.'],
                ['type' => 'note', 'text' => "Didn't create an account? You can safely ignore this email."],
            ],
            'shareCreatedMail' => [
                self::text('{{ sender_name }} shared {{ share.file_count }} file with you.', 'singleFile'),
                self::text('{{ sender_name }} shared {{ share.file_count }} files with you.', 'multipleFiles'),
                self::text('Click the button below to access your files.'),
            ],
            'shareDownloadedMail' => [
                self::text('Just thought you\'d like to know that your share "{{ share.name }}" was downloaded.'),
                ['type' => 'note', 'text' => "We'll only send this the first time a share is downloaded."],
            ],
            'shareExpiryWarningMail' => [
                self::text('This is a reminder that your share ({{ share.name }} / {{ share.long_id }}) will expire in {{ share_expires_in }}.'),
                self::text('You can extend the expiry date in the "My Shares" section of the app.'),
            ],
            'shareExpiredWarningMail' => [
                self::text('This is a reminder that your share ({{ share.name }} / {{ share.long_id }}) has expired.'),
                ...$downloads,
                self::text('You can revive it in the "My Shares" section of the app.'),
            ],
            'shareDeletionWarningMail' => [
                self::text('This is a reminder that your share ({{ share.name }} / {{ share.long_id }}) will be deleted in {{ deletes_in }}.'),
                ...$downloads,
                self::text('You can revive it in the "My Shares" section of the app. This will prevent it from being deleted.'),
            ],
            'shareDeletedWarningMail' => [
                self::text('This is a reminder that your share "{{ share.name }}" ({{ share.long_id }}) has been deleted.'),
                ...$downloads,
                self::text('This share can no longer be revived.'),
            ],
            'reverseShareInviteMail' => [
                self::text('{{ sender_name }} is requesting files from you.'),
                self::text('Click the button below to log in to your account and upload files for {{ sender_name }}.', 'existing'),
                self::text('Click the button below to accept the request and upload files for {{ sender_name }}.', 'guest'),
                ['type' => 'callout', 'text' => 'Message: {{ invite.message }}', 'when' => 'message'],
            ],
            'liveshareInviteMail' => [
                self::text('{{ inviterName }} has invited you to join the liveshare {{ liveshareName }} as a {{ role }}.'),
                self::text('Click the button below to accept the invitation and start collaborating.'),
            ],
        };

        $blocks = [['type' => 'heading', 'text' => $greeting], ...$body];
        if (isset($original['action_url'])) {
            $blocks[] = $name === 'reverseShareInviteMail'
                ? ['type' => 'action', 'text' => 'Accept Request', 'existingText' => 'Log In & Upload']
                : ['type' => 'action', 'text' => preg_replace('/\s+/', ' ', $original['action_text'])];
        }

        return ['header' => $original['header'], 'accent' => 'inherit', 'blocks' => $blocks];
    }

    private static function text(string $text, ?string $when = null): array
    {
        return array_filter(['type' => 'text', 'text' => $text, 'when' => $when]);
    }
}
