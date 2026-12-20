<?php

namespace App\Settings;

use App\Models\User;
use Illuminate\Support\Collection;

final class SettingAccess
{
    /**
     * Explicit visibility for every seeded setting key.
     * Unknown keys default to Admin (fail closed for non-admins).
     *
     * @var array<string, SettingVisibility>
     */
    private const MAP = [
        // ui.strings
        'application_name' => SettingVisibility::Public,
        'login_message' => SettingVisibility::Public,

        // ui.css
        'css_primary_color' => SettingVisibility::Public,
        'css_secondary_color' => SettingVisibility::Public,
        'css_accent_color' => SettingVisibility::Public,
        'css_accent_color_light' => SettingVisibility::Public,

        // ui.logo
        'logo' => SettingVisibility::Public,
        'logo_width' => SettingVisibility::Public,

        // ui
        'use_my_backgrounds' => SettingVisibility::Public,
        'background_slideshow_speed' => SettingVisibility::Public,
        'show_powered_by' => SettingVisibility::Public,

        // ui.layout. The main page reads these to place the upload panel.
        'upload_layout' => SettingVisibility::Public,
        'upload_show_my_shares' => SettingVisibility::Public,

        // system
        'application_url' => SettingVisibility::Admin,
        'default_language' => SettingVisibility::Public,
        'show_language_selector' => SettingVisibility::Public,
        'trusted_proxies' => SettingVisibility::Admin,

        // system.shares
        'max_expiry_time' => SettingVisibility::Public,
        'default_expiry_time' => SettingVisibility::Public,
        'expiry_warning_days' => SettingVisibility::Admin,
        'deletion_warning_days' => SettingVisibility::Admin,
        'max_share_size' => SettingVisibility::Public,
        'max_share_size_unit' => SettingVisibility::Public,
        'clean_files_after_days' => SettingVisibility::Admin,
        'default_upload_mode' => SettingVisibility::Public,
        'allow_direct_uploads' => SettingVisibility::Public,
        'allow_chunked_uploads' => SettingVisibility::Public,
        'allow_reverse_shares' => SettingVisibility::Public,
        // Read by the uploader to decide how many uploads to run at once.
        'upload_parallel_connections' => SettingVisibility::Public,
        // Read by My Shares to show the Replace file button to share owners.
        'allow_file_replacement' => SettingVisibility::Public,
        'share_url_mode' => SettingVisibility::Admin,
        'share_url_pattern' => SettingVisibility::Admin,

        // system.smtp. Only the password is Secret: the rest has to show in the
        // admin form so people can see how mail is set up.
        'smtp_host' => SettingVisibility::Admin,
        'smtp_port' => SettingVisibility::Admin,
        'smtp_encryption' => SettingVisibility::Admin,
        'smtp_username' => SettingVisibility::Admin,
        'smtp_password' => SettingVisibility::Secret,
        'smtp_sender_name' => SettingVisibility::Admin,
        'smtp_sender_address' => SettingVisibility::Admin,
        // How mail is sent (smtp or microsoft_graph) and the Microsoft 365
        // app registration. Only the client secret is Secret, like the SMTP
        // password.
        'mail_transport' => SettingVisibility::Admin,
        'mail_graph_tenant_id' => SettingVisibility::Admin,
        'mail_graph_client_id' => SettingVisibility::Admin,
        'mail_graph_client_secret' => SettingVisibility::Secret,
        'mail_graph_sender' => SettingVisibility::Admin,

        // system.emails
        'emails_share_downloaded_enabled' => SettingVisibility::Admin,
        'emails_share_expiry_warning_enabled' => SettingVisibility::Admin,
        'emails_share_expired_warning_enabled' => SettingVisibility::Admin,
        'emails_share_deletion_warning_enabled' => SettingVisibility::Admin,
        'emails_share_deleted_enabled' => SettingVisibility::Admin,
        'email_template_fallback_text' => SettingVisibility::Admin,

        // system.emails.subjects
        'email_subject_accountCreatedMail.twig' => SettingVisibility::Admin,
        'email_subject_passwordResetMail.twig' => SettingVisibility::Admin,
        'email_subject_reverseShareInviteMail.twig' => SettingVisibility::Admin,
        'email_subject_shareCreatedMail.twig' => SettingVisibility::Admin,
        'email_subject_shareDeletedWarningMail.twig' => SettingVisibility::Admin,
        'email_subject_shareDeletionWarningMail.twig' => SettingVisibility::Admin,
        'email_subject_shareDownloadedMail.twig' => SettingVisibility::Admin,
        'email_subject_shareExpiredWarningMail.twig' => SettingVisibility::Admin,
        'email_subject_shareExpiryWarningMail.twig' => SettingVisibility::Admin,
        'email_subject_emailVerificationMail.twig' => SettingVisibility::Admin,
        'email_subject_liveshareInviteMail.twig' => SettingVisibility::Admin,

        // system.auth
        // The login page reads this to decide which ways to sign in it shows.
        'login_page_mode' => SettingVisibility::Public,
        'self_registration_enabled' => SettingVisibility::Public,
        'self_registration_allow_any_domain' => SettingVisibility::Admin,
        'self_registration_allowed_domains' => SettingVisibility::Admin,

        // system.security. The sign-in screen doesn't need it: the server
        // says when someone has to set up two-factor.
        'mfa_required_for' => SettingVisibility::Admin,
        // The sign-in screen shows the passkey button when this is on.
        'passkey_login_enabled' => SettingVisibility::Public,
        // The profile page asks the API tokens endpoint, which says whether
        // tokens are on, so nobody else needs to read this.
        'api_tokens_enabled' => SettingVisibility::Admin,

        // system.notifications. My Account reads the first to decide whether
        // to offer the Notifications tab.
        'notification_channels_user_enabled' => SettingVisibility::Public,
        'notification_channels_allow_private' => SettingVisibility::Admin,

        // system.licence. Admin rather than Secret: the licence isn't a secret.
        // /api/app/v1/config returns it to anyone, signed in or not, because the
        // mobile app reads it before sign-in. The app checks the signature and
        // that the licence's domain matches the server the user connected to,
        // so a copied licence does nothing on any other domain.
        'licence' => SettingVisibility::Admin,
        // The licence key is a secret, like an API token: the server uses it to
        // fetch the licence from erugo.app. See LicenceService.
        'licence_key' => SettingVisibility::Secret,
        'licence_status' => SettingVisibility::Admin,

        // system.liveshares
        'liveshares_enabled' => SettingVisibility::Public,
        'liveshares_max_size' => SettingVisibility::Public,
        'liveshares_max_size_unit' => SettingVisibility::Public,
        'liveshares_max_files_per_user' => SettingVisibility::Public,
    ];

    public static function visibility(string $key): SettingVisibility
    {
        return self::MAP[$key] ?? SettingVisibility::Admin;
    }

    public static function canRead(?User $user, string $key): bool
    {
        if ($user?->admin) {
            return true;
        }

        // Live share settings stay hidden from non-admins while the feature is
        // switched off (ERUGO_LIVESHARES).
        if (str_starts_with($key, 'liveshares_') && !self::livesharesAvailable()) {
            return false;
        }

        // Public only for non-admins. Secret keys are admin-only too, and on top
        // of that their values are never sent out (see forResponse()).
        return self::visibility($key) === SettingVisibility::Public;
    }

    public static function isSecret(string $key): bool
    {
        return self::visibility($key) === SettingVisibility::Secret;
    }

    /**
     * Turn settings into what the API sends. A Secret setting goes out with an
     * empty value and an is_set flag, so the admin UI can say a value is saved
     * without ever receiving it.
     *
     * @param  iterable<\App\Models\Setting>  $settings
     * @return list<array<string, mixed>>
     */
    public static function forResponse(iterable $settings): array
    {
        $out = [];

        foreach ($settings as $setting) {
            $data = $setting->toArray();

            if (self::isSecret($setting->key)) {
                $data['is_set'] = (string) $setting->value !== '';
                $data['value'] = '';
            }

            $out[] = $data;
        }

        return $out;
    }

    /**
     * @param  Collection<int, \App\Models\Setting>  $settings
     * @return Collection<int, \App\Models\Setting>
     */
    public static function filterReadable(?User $user, Collection $settings): Collection
    {
        if ($user?->admin) {
            return $settings->values();
        }

        return $settings
            ->filter(fn ($setting) => self::canRead($user, $setting->key))
            ->values();
    }

    /**
     * @return list<string>
     */
    private static function livesharesAvailable(): bool
    {
        try {
            return \App\Support\Liveshares::available();
        } catch (\Throwable) {
            // No app container (plain unit tests): treat the feature as off.
            return false;
        }
    }

    public static function keys(): array
    {
        return array_keys(self::MAP);
    }
}
