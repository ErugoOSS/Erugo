<?php

namespace App\Http\Controllers;

use App\Services\TwoFactor;
use App\Support\ApiTokens;
use App\Models\NotificationChannel;
use App\Support\UploadLayout;
use App\Settings\SmtpPasswordGuard;
use Illuminate\Http\Request;
use App\Models\Setting;
use App\Settings\SettingAccess;
use App\Http\Middleware\TrustProxies;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use App\Utils\FileHelper;
use App\Services\SettingsService;
use App\Services\LicenceService;
use App\Services\StorageEncryption;
class SettingsController extends Controller
{
    /**
     * Content-Security-Policy for SVGs we serve. An SVG opened on its own is
     * a page on this site, and any script in it would run with the user's
     * cookies, so SVGs may not run or load anything.
     */
    public const SVG_CSP = "default-src 'none'; style-src 'unsafe-inline'; img-src data:; sandbox";

    private static function svgHeaders(): array
    {
        return [
            'Content-Type' => 'image/svg+xml',
            'Content-Security-Policy' => self::SVG_CSP,
            'X-Content-Type-Options' => 'nosniff',
        ];
    }

    private const ON_OFF_SETTINGS = [
        ApiTokens::SETTING_ENABLED,
        NotificationChannel::SETTING_USER_ENABLED,
        NotificationChannel::SETTING_ALLOW_PRIVATE,
    ];

    public function write(Request $request)
    {
        $request->validate([
            'settings' => 'required|array',
            'settings.*.key' => 'required|string|max:255',
            'settings.*.value' => 'string|nullable|max:65535',
            'settings.*.clear' => 'sometimes|boolean',
        ]);

        $errors = [];
        $savedSettings = [];

        $changes = [];
        $smtpPasswordGiven = false;
        // Checked against the values as they will be saved, so the checks
        // and the save below can't disagree about what was sent.
        foreach ($request->settings as $settingData) {
            $changes[$settingData['key']] = self::submittedValue($settingData);
            if ($settingData['key'] === 'smtp_password'
                && (!empty($settingData['clear']) || (string) self::submittedValue($settingData) !== '')) {
                $smtpPasswordGiven = true;
            }
        }
        if (array_key_exists(TwoFactor::SETTING_REQUIRED_FOR, $changes)
            && !in_array($changes[TwoFactor::SETTING_REQUIRED_FOR], TwoFactor::POLICIES, true)) {
            $message = 'Two-factor policy must be one of: ' . implode(', ', TwoFactor::POLICIES);
            return response()->json([
                'status' => 'error',
                'message' => $message,
                'errors' => [['key' => TwoFactor::SETTING_REQUIRED_FOR, 'error' => $message]],
            ], 422);
        }

        if (array_key_exists(UploadLayout::SETTING_LAYOUT, $changes)
            && !in_array($changes[UploadLayout::SETTING_LAYOUT], UploadLayout::LAYOUTS, true)) {
            $message = 'Upload layout must be one of: ' . implode(', ', UploadLayout::LAYOUTS);
            return response()->json([
                'status' => 'error',
                'message' => $message,
                'errors' => [['key' => UploadLayout::SETTING_LAYOUT, 'error' => $message]],
            ], 422);
        }

        // Turning encryption on without a key would leave new files plain
        // while the setting says otherwise.
        if (array_key_exists(StorageEncryption::SETTING_ENABLED, $changes)
            && $changes[StorageEncryption::SETTING_ENABLED] === 'true'
            && app(SettingsService::class)->get(StorageEncryption::SETTING_ENABLED) !== true
            && !app(StorageEncryption::class)->hasKey()) {
            $message = 'Set the STORAGE_ENCRYPTION_KEY environment variable before turning encryption on.';
            return response()->json([
                'status' => 'error',
                'code' => 'storage_key_missing',
                'message' => $message,
                'errors' => [['key' => StorageEncryption::SETTING_ENABLED, 'error' => $message]],
            ], 422);
        }

        // These switch a feature off for everyone, so a value that isn't
        // clearly on or off is refused instead of being read as "on".
        foreach (self::ON_OFF_SETTINGS as $key) {
            if (array_key_exists($key, $changes) && !in_array($changes[$key], ['true', 'false'], true)) {
                $message = $key . ' must be true or false';
                return response()->json([
                    'status' => 'error',
                    'message' => $message,
                    'errors' => [['key' => $key, 'error' => $message]],
                ], 422);
            }
        }

        if (SmtpPasswordGuard::needsPassword($changes, $smtpPasswordGiven)) {
            return response()->json([
                'status' => 'error',
                'message' => SmtpPasswordGuard::MESSAGE,
                'errors' => [['key' => 'smtp_password', 'error' => SmtpPasswordGuard::MESSAGE]],
            ], 422);
        }

        // All or nothing: if one entry fails (a password too long for the
        // column, say), the others mustn't be saved without it. Otherwise a
        // new mail server could go in with the stored password still in place.
        DB::beginTransaction();

        foreach ($request->settings as $settingData) {
            try {
                $setting = Setting::where('key', $settingData['key'])->first();
                
                if (!$setting) {
                    throw new \Exception('Setting does not exist');
                }

                $value = $settingData['value'] ?? null;

                if (in_array($setting->key, ['licence', 'licence_key', 'licence_status'], true)) {
                    $this->writeLicenceSetting($setting->key, $value, !empty($settingData['clear']));
                    $savedSettings[] = $setting->fresh();
                    continue;
                }

                $value = self::submittedValue($settingData);

                // The UI never receives secret values, so an empty one means
                // "leave it as it is". Clearing a secret has to be asked for.
                if (SettingAccess::isSecret($setting->key)) {
                    if (!empty($settingData['clear'])) {
                        $value = '';
                    } elseif ($value === null || $value === '') {
                        continue;
                    }
                }

                $setting->key = $settingData['key'];
                // An old password has no use once it's replaced.
                $setting->previous_value = SettingAccess::isSecret($setting->key) ? null : $setting->value;
                $setting->value = $value;
                $setting->save();

                $savedSettings[] = $setting;
            } catch (\Exception $e) {
                $errors[] = [
                    'key' => $settingData['key'],
                    'error' => 'Failed to save setting',
                ];
                // Nothing is kept once one entry fails, so stop here. Postgres
                // also refuses every later query until the rollback, which
                // would list settings that had nothing wrong with them.
                break;
            }
        }

        if (!empty($errors)) {
            DB::rollBack();
            return response()->json([
                'status' => 'error',
                'message' => 'Some settings could not be saved',
                'errors' => $errors,
            ], 422);
        }
        DB::commit();

        // If application_url was saved, keep the CORS origin in sync unless the
        // operator has intentionally set it to a different value.
        $appUrlSetting = collect($savedSettings)->firstWhere('key', 'application_url');
        if ($appUrlSetting) {
            $newUrl      = $appUrlSetting->value ?? '';
            $oldUrl      = $appUrlSetting->previous_value ?? '';
            $corsEnv     = env('CORS_ORIGIN', '');

            // Sync when CORS_ORIGIN was not set, or when it was already tracking
            // application_url (i.e. they were the same value before this save).
            if ($corsEnv === '' || $corsEnv === $oldUrl) {
                file_put_contents(storage_path('cors.origin'), $newUrl);
            }
        }

        // Clear settings cache after successful save
        app(SettingsService::class)->clearCache();

        return response()->json([
            'status' => 'success',
            'message' => 'Settings saved successfully',
            'data' => [
                'settings' => SettingAccess::forResponse($savedSettings),
            ]
        ]);
    }

    /**
     * The value a settings entry asks to store. Older versions of the
     * settings screen sent empty values as the text "null", and a browser tab
     * still running that code can keep doing so, so that means a real null.
     */
    private static function submittedValue(array $settingData): ?string
    {
        $value = $settingData['value'] ?? null;

        return $value === 'null' ? null : $value;
    }

    /**
     * The licence settings go through LicenceService, which works out whether
     * the admin pasted a licence key or a licence string and stores the key
     * encrypted.
     */
    private function writeLicenceSetting(string $key, ?string $value, bool $clear): void
    {
        $licence = app(LicenceService::class);
        $value = trim((string) $value);

        // The licence box on the settings screen.
        if ($key === 'licence_key') {
            if ($clear) {
                $licence->submit('');
            } elseif ($value !== '') {
                $licence->submit($value);
            }
            return;
        }

        // The settings screen sends "licence" back with every save. Once a key
        // is in charge of it that copy may be out of date, so it is ignored.
        // A screen from before licence keys can still paste one here.
        if ($key === 'licence' && (!$licence->hasKey() || LicenceService::looksLikeKey($value))) {
            $licence->submit($value);
        }

        // licence_status is only ever written by the server.
    }

    public function licenceStatus()
    {
        return response()->json([
            'status' => 'success',
            'data' => app(LicenceService::class)->status(),
        ]);
    }

    public function refreshLicence()
    {
        $licence = app(LicenceService::class);
        $licence->refresh();

        return response()->json([
            'status' => 'success',
            'data' => $licence->status(),
        ]);
    }

    public function read(Request $request, $key)
    {
        $setting = Setting::where('key', $key)->first();
        if (!$setting) {
            return response()->json([
                'status' => 'error',
                'message' => 'Setting not found',
            ], 404);
        }

        if (!SettingAccess::canRead(Auth::user(), $setting->key)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Forbidden',
            ], 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'setting' => SettingAccess::forResponse([$setting])[0],
            ]
        ]);
    }

    public function readGroup(Request $request, $group)
    {

        $query = Setting::query();

        if (str_ends_with($group, '.*')) {
            // For patterns like "general.*"
            $baseGroup = rtrim($group, '.*');
            $query->where(function ($q) use ($baseGroup) {
                $q->where('group', $baseGroup)  // Matches exact base group
                    ->orWhere('group', 'LIKE', $baseGroup . '.%');  // Matches anything with baseGroup.
            });
        } else {
            // For exact matches like "general" or "general.shares"
            $query->where('group', $group);
        }

        $settings = SettingAccess::filterReadable(Auth::user(), $query->get());

        return response()->json([
            'status' => 'success',
            'data' => [
                'settings' => SettingAccess::forResponse($settings),
            ]
        ]);
    }

    public function writeLogo(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'logo' => 'required|image:allow_svg|mimes:png,svg|max:2048',
        ]);

        if ($validator->fails()) {
            // Map validation rule to error code for frontend translation
            $failedRules = $validator->failed();
            $errorCode = 'validation_failed';
            
            if (isset($failedRules['logo']['Max'])) {
                $errorCode = 'file_too_large';
            } elseif (isset($failedRules['logo']['Mimes'])) {
                $errorCode = 'invalid_file_type';
            } elseif (isset($failedRules['logo']['Image'])) {
                $errorCode = 'invalid_image';
            } elseif (isset($failedRules['logo']['Required'])) {
                $errorCode = 'file_required';
            }

            return response()->json([
                'status' => 'error',
                'error_code' => $errorCode,
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        $logo = $request->file('logo');
        
        try {
            $stored = \App\Settings\LogoStorage::store($logo);
            
            if (!$stored) {
                Log::error('Failed to store logo file');
                return response()->json([
                    'status' => 'error',
                    'message' => 'Failed to save logo file',
                ], 500);
            }

            return response()->json([
                'status' => 'success',
                'message' => 'Logo updated successfully',
            ]);
        } catch (\Exception $e) {
            Log::error('Logo upload error: ' . $e->getMessage());
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to save logo',
            ], 500);
        }
    }

    public function deleteLogo()
    {
        try {
            // Check if default logo exists in storage
            if (!Storage::disk('public')->exists('images/_default-logo.png')) {
                Log::error('Default logo not found in storage');
                return response()->json([
                    'status' => 'error',
                    'message' => 'Default logo not found',
                ], 404);
            }
            
            \App\Settings\LogoStorage::reset();

            // Update the logo setting to show the default logo filename
            $logoSetting = Setting::where('key', 'logo')->where('group', 'ui.logo')->first();
            if ($logoSetting) {
                $logoSetting->previous_value = $logoSetting->value;
                $logoSetting->value = 'erugo-logo.png';
                $logoSetting->save();
                
                // Clear settings cache after modifying setting
                app(SettingsService::class)->clearCache();
            }

            return response()->json([
                'status' => 'success',
                'message' => 'Logo reset to default successfully',
            ]);
        } catch (\Exception $e) {
            Log::error('Logo reset error: ' . $e->getMessage());
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to reset logo',
            ], 500);
        }
    }

    public function writeFavicon(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'favicon' => 'required|file|mimes:png,svg|max:1024',
        ]);

        if ($validator->fails()) {
            // Map validation rule to error code for frontend translation
            $failedRules = $validator->failed();
            $errorCode = 'validation_failed';
            
            if (isset($failedRules['favicon']['Max'])) {
                $errorCode = 'file_too_large';
            } elseif (isset($failedRules['favicon']['Mimes'])) {
                $errorCode = 'invalid_file_type';
            } elseif (isset($failedRules['favicon']['Required'])) {
                $errorCode = 'file_required';
            } elseif (isset($failedRules['favicon']['File'])) {
                $errorCode = 'invalid_file';
            }

            return response()->json([
                'status' => 'error',
                'error_code' => $errorCode,
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        $favicon = $request->file('favicon');
        $extension = FileHelper::sanitizeFileExtension($favicon->getClientOriginalName());
        
        // Ensure extension is one of the allowed types (extra safety after validation)
        if (!in_array($extension, ['png', 'svg'])) {
            return response()->json([
                'status' => 'error',
                'error_code' => 'invalid_file_type',
                'message' => 'Invalid file extension',
            ], 422);
        }
        
        // Always store as favicon.png or favicon.svg
        $filename = 'favicon.' . $extension;
        
        // Delete any existing favicon files first
        if (Storage::disk('public')->exists('favicon.png')) {
            Storage::disk('public')->delete('favicon.png');
        }
        if (Storage::disk('public')->exists('favicon.svg')) {
            Storage::disk('public')->delete('favicon.svg');
        }
        
        // Store the new favicon
        Storage::disk('public')->put($filename, file_get_contents($favicon));

        return response()->json([
            'status' => 'success',
            'message' => 'Favicon updated successfully',
            'data' => [
                'filename' => $filename,
            ]
        ]);
    }

    public function deleteFavicon()
    {
        $deleted = false;
        
        if (Storage::disk('public')->exists('favicon.png')) {
            Storage::disk('public')->delete('favicon.png');
            $deleted = true;
        }
        if (Storage::disk('public')->exists('favicon.svg')) {
            Storage::disk('public')->delete('favicon.svg');
            $deleted = true;
        }

        return response()->json([
            'status' => 'success',
            'message' => $deleted ? 'Favicon deleted successfully' : 'No custom favicon to delete',
        ]);
    }

    public function getFavicon()
    {
        // Check for custom favicon (PNG first, then SVG)
        if (Storage::disk('public')->exists('favicon.png')) {
            $path = Storage::disk('public')->path('favicon.png');
            return response()->file($path, ['Content-Type' => 'image/png']);
        }
        
        if (Storage::disk('public')->exists('favicon.svg')) {
            $path = Storage::disk('public')->path('favicon.svg');
            return response()->file($path, self::svgHeaders());
        }
        
        // Fall back to default icon.svg
        $defaultPath = public_path('icon.svg');
        if (file_exists($defaultPath)) {
            return response()->file($defaultPath, self::svgHeaders());
        }
        
        abort(404);
    }

    public function hasFavicon()
    {
        $hasCustomFavicon = Storage::disk('public')->exists('favicon.png') || 
                           Storage::disk('public')->exists('favicon.svg');
        
        $filename = null;
        if (Storage::disk('public')->exists('favicon.png')) {
            $filename = 'favicon.png';
        } elseif (Storage::disk('public')->exists('favicon.svg')) {
            $filename = 'favicon.svg';
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'has_custom_favicon' => $hasCustomFavicon,
                'filename' => $filename,
            ]
        ]);
    }

    /**
     * Whether stored files can be encrypted: a valid STORAGE_ENCRYPTION_KEY
     * is set, the setting, and whether the setting is on without a key. The
     * key itself never leaves the server.
     */
    public function storageEncryptionStatus()
    {
        $encryption = app(StorageEncryption::class);

        return response()->json([
            'status' => 'success',
            'data' => [
                'key_configured' => $encryption->hasKey(),
                'enabled' => $encryption->isEnabled(),
                'misconfigured' => $encryption->isMisconfigured(),
            ]
        ]);
    }

    /**
     * Report whether Erugo is receiving forwarded-IP headers from a peer that is not
     * covered by the trusted_proxies setting. When it is, rate limiting and download
     * logs are keyed on the peer address rather than the real client.
     */
    public function proxyStatus()
    {
        $detected = Cache::get(TrustProxies::MISCONFIGURATION_CACHE_KEY);

        return response()->json([
            'status' => 'success',
            'data' => [
                'trusted_proxies' => (string) (app(SettingsService::class)->get('trusted_proxies') ?? ''),
                'untrusted_forwarded_headers' => is_array($detected),
                'observed_peer' => $detected['peer'] ?? null,
                'observed_at' => $detected['detected_at'] ?? null,
            ]
        ]);
    }
}
