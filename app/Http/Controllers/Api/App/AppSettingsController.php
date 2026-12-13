<?php

namespace App\Http\Controllers\Api\App;

use App\Settings\SmtpPasswordGuard;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\UpdateBrandingSettingsRequest;
use App\Http\Requests\Settings\UpdateGeneralSettingsRequest;
use App\Http\Requests\Settings\UpdateSharesSettingsRequest;
use App\Http\Requests\Settings\UpdateSmtpSettingsRequest;
use App\Services\LicenceService;
use App\Services\SettingsRepository;
use App\Settings\SettingAccess;
use App\Support\MailTransport;
use Illuminate\Http\JsonResponse;

class AppSettingsController extends Controller
{
    /**
     * Branding settings span multiple DB groups, so we map each setting to its group.
     */
    private const BRANDING_SETTINGS = [
        'ui.strings' => ['application_name', 'login_message'],
        'ui.logo' => ['logo_width'],
        'ui.css' => ['css_primary_color', 'css_secondary_color', 'css_accent_color', 'css_accent_color_light'],
        'ui' => ['use_my_backgrounds', 'background_slideshow_speed', 'show_powered_by'],
    ];

    /**
     * Boolean fields in branding settings that need type normalization.
     */
    private const BRANDING_BOOLEAN_FIELDS = [
        'use_my_backgrounds',
        'show_powered_by',
    ];

    /**
     * Sent in place of a stored secret. The iOS app shows it in the password
     * field and sends it back unchanged when the admin doesn't type a new one.
     */
    private const SECRET_MASK = '********';

    public function __construct(
        private SettingsRepository $settingsRepository
    ) {}

    /**
     * Get shares settings.
     */
    public function getShares(): JsonResponse
    {
        return response()->json([
            'status' => 'success',
            'data' => $this->group('system.shares')
        ]);
    }

    /**
     * Update shares settings.
     */
    public function updateShares(UpdateSharesSettingsRequest $request): JsonResponse
    {
        $this->settingsRepository->updateGroup('system.shares', $request->validated());
        
        return response()->json([
            'status' => 'success',
            'data' => $this->group('system.shares')
        ]);
    }

    /**
     * Get general settings.
     */
    public function getGeneral(): JsonResponse
    {
        return response()->json([
            'status' => 'success',
            'data' => $this->group('system')
        ]);
    }

    /**
     * Update general settings.
     */
    public function updateGeneral(UpdateGeneralSettingsRequest $request): JsonResponse
    {
        $this->settingsRepository->updateGroup('system', $request->validated());
        
        return response()->json([
            'status' => 'success',
            'data' => $this->group('system')
        ]);
    }

    /**
     * Get branding settings.
     * 
     * Branding settings span multiple DB groups, so we aggregate them here.
     */
    public function getBranding(): JsonResponse
    {
        $result = [];
        
        foreach (self::BRANDING_SETTINGS as $group => $keys) {
            $groupSettings = $this->group($group);
            foreach ($keys as $key) {
                if (isset($groupSettings[$key])) {
                    $result[$key] = $groupSettings[$key];
                }
            }
        }
        
        // Normalize boolean fields to ensure consistent types
        foreach (self::BRANDING_BOOLEAN_FIELDS as $field) {
            if (array_key_exists($field, $result)) {
                $result[$field] = (bool) $result[$field];
            }
        }
        
        return response()->json([
            'status' => 'success',
            'data' => $result
        ]);
    }

    /**
     * Update branding settings.
     * 
     * Routes each setting to its correct DB group.
     */
    public function updateBranding(UpdateBrandingSettingsRequest $request): JsonResponse
    {
        $validated = $request->validated();
        
        // Route each setting to its correct group
        foreach (self::BRANDING_SETTINGS as $group => $keys) {
            $groupData = array_intersect_key($validated, array_flip($keys));
            if (!empty($groupData)) {
                $this->settingsRepository->updateGroup($group, $groupData);
            }
        }
        
        // Return combined result
        return $this->getBranding();
    }

    /**
     * Get SMTP settings.
     */
    public function getSmtp(): JsonResponse
    {
        return response()->json([
            'status' => 'success',
            'data' => $this->group('system.smtp')
        ]);
    }

    /**
     * Update SMTP settings.
     *
     * The password is only changed when a new one is sent. The mask, an empty
     * value or null all leave it alone, and clear_smtp_password removes it.
     * The Microsoft 365 client secret works the same way, with
     * clear_mail_graph_client_secret.
     */
    public function updateSmtp(UpdateSmtpSettingsRequest $request): JsonResponse
    {
        $data = $request->validated();

        $clearPassword = !empty($data['clear_smtp_password']);
        unset($data['clear_smtp_password']);
        $clearGraphSecret = !empty($data['clear_mail_graph_client_secret']);
        unset($data['clear_mail_graph_client_secret']);

        $data = $this->withoutUnchangedSecrets($data);

        if (SmtpPasswordGuard::needsPassword($data, $clearPassword || array_key_exists('smtp_password', $data))) {
            return response()->json([
                'status' => 'error',
                'code' => 'SMTP_PASSWORD_REQUIRED',
                'message' => SmtpPasswordGuard::MESSAGE,
            ], 422);
        }

        if (MailTransport::needsClientSecret($data, $clearGraphSecret || array_key_exists('mail_graph_client_secret', $data))) {
            return response()->json([
                'status' => 'error',
                'code' => 'MAIL_GRAPH_SECRET_REQUIRED',
                'message' => MailTransport::SECRET_REQUIRED_MESSAGE,
            ], 422);
        }

        if ($clearPassword) {
            $data['smtp_password'] = '';
        }
        if ($clearGraphSecret) {
            $data['mail_graph_client_secret'] = '';
        }

        $this->settingsRepository->updateGroup('system.smtp', $data);

        return response()->json([
            'status' => 'success',
            'data' => $this->group('system.smtp')
        ]);
    }

    /**
     * Get licence settings.
     */
    public function getLicence(): JsonResponse
    {
        return response()->json([
            'status' => 'success',
            'data' => $this->licenceData()
        ]);
    }

    /**
     * Update licence settings. "licence" takes a licence key (the server then
     * fetches the licence from erugo.app and keeps it fresh), a licence string,
     * or nothing to remove the licence.
     */
    public function updateLicence(\Illuminate\Http\Request $request): JsonResponse
    {
        $data = $request->validate([
            'licence' => 'nullable|string|max:65535'
        ]);

        if (array_key_exists('licence', $data)) {
            app(LicenceService::class)->submit($data['licence']);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->licenceData()
        ]);
    }

    /**
     * The licence as the app's admin screen is sent it: the licence string as
     * before, whether a key is saved (never the key), and how the last fetch
     * from erugo.app went.
     */
    private function licenceData(): array
    {
        $licence = app(LicenceService::class);

        return [
            'licence' => (string) \App\Models\Setting::where('key', 'licence')->value('value'),
            'licence_key_set' => $licence->hasKey(),
            'licence_status' => $licence->status(),
        ];
    }

    /**
     * A group of settings as the app is sent them. Secret settings (see
     * SettingAccess) never leave the server: the app gets the mask when one is
     * stored or null when not, plus a <key>_set flag.
     */
    private function group(string $group): array
    {
        $settings = $this->settingsRepository->getGroup($group);

        foreach ($settings as $key => $value) {
            if (SettingAccess::isSecret($key)) {
                $isSet = $value !== null && $value !== '';
                $settings[$key] = $isSet ? self::SECRET_MASK : null;
                $settings[$key . '_set'] = $isSet;
            }
        }

        return $settings;
    }

    /**
     * Drop any secret the request didn't really change. The app never has the
     * stored value, so the mask, an empty value or null mean "keep it".
     */
    private function withoutUnchangedSecrets(array $data): array
    {
        foreach ($data as $key => $value) {
            if (SettingAccess::isSecret($key) && in_array($value, [null, '', self::SECRET_MASK], true)) {
                unset($data[$key]);
            }
        }

        return $data;
    }
}
