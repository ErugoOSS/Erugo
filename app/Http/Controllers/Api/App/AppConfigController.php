<?php

namespace App\Http\Controllers\Api\App;

use App\Http\Controllers\Controller;
use App\Models\AuthProvider;
use App\Models\Theme;
use App\Services\SettingsService;
use App\Support\Liveshares;
use App\Support\ShareLinks;
use App\Services\TwoFactor;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Storage;

class AppConfigController extends Controller
{
    /**
     * Get the fully qualified class name for an auth provider
     */
    private function getProviderClass(string $class): string
    {
        return "App\\AuthProviders\\" . $class . "AuthProvider";
    }

    /**
     * Check if a provider class exists
     */
    private function classExists(string $class): bool
    {
        $classWithoutNamespace = str_replace('App\\AuthProviders\\', '', $class);
        $path = app_path('AuthProviders/' . $classWithoutNamespace . '.php');
        return file_exists($path) && class_exists($class);
    }

    /**
     * Get consolidated configuration for app bootstrapping
     */
    public function getConfig(): JsonResponse
    {
        $settings = app(SettingsService::class);
        $livesharesAvailable = Liveshares::available();
        
        // Get enabled auth providers with icons from provider classes
        $authProviders = AuthProvider::where('enabled', true)
            ->get()
            ->map(function ($provider) {
                $class = $this->getProviderClass($provider->provider_class);
                if (!$this->classExists($class)) {
                    return null;
                }
                return [
                    'id' => $provider->id,
                    'uuid' => $provider->uuid,
                    'name' => $provider->name,
                    'type' => $provider->provider_class,
                    'icon' => $class::getIcon(),
                    'allow_registration' => (bool) $provider->allow_registration,
                ];
            })
            ->filter() // Remove nulls from providers with missing classes
            ->values(); // Re-index array

        return response()->json([
            'status' => 'success',
            'data' => [
                'instance' => [
                    'name' => $settings->get('application_name') ?? config('app.name'),
                    'url' => $settings->get('application_url') ?? config('app.url'),
                    // The address share links start with, if the admin set one
                    // (Settings > System > Shares). null: build them from the
                    // address the app is connected to, as before.
                    'share_url_base' => ShareLinks::configured() ?: null,
                    'version' => config('app.version', '1.0.0'),
                ],
                'features' => [
                    'self_registration_enabled' => (bool) $settings->get('self_registration_enabled'),
                    'reverse_shares_enabled' => (bool) $settings->get('allow_reverse_shares'),
                    'external_auth_enabled' => $authProviders->isNotEmpty(),
                    'liveshares_enabled' => Liveshares::enabled(),
                    'passkey_login_enabled' => app(TwoFactor::class)->passkeyLoginEnabled(),
                    // Always true from 0.5.0: this version can take a licence
                    // key. erugo.app checks for it before selling a licence,
                    // so it doesn't have to compare version strings. Older
                    // versions don't send the field at all.
                    'licence_keys' => true,
                ],
                'limits' => [
                    'max_share_size_bytes' => $settings->getMaxUploadSize(),
                    'max_share_size_formatted' => $this->formatBytes($settings->getMaxUploadSize()),
                    'max_expiry_days' => $settings->get('max_expiry_time'),
                    'default_expiry_days' => $settings->get('default_expiry_time'),
                    // Live share settings stay hidden while ERUGO_LIVESHARES is off,
                    // as they are in the web settings API.
                    'liveshare_max_size_bytes' => $livesharesAvailable ? $this->getLiveshareMaxSizeBytes($settings) : null,
                    'liveshare_max_size_formatted' => $livesharesAvailable ? $this->formatBytes($this->getLiveshareMaxSizeBytes($settings)) : null,
                    'liveshare_max_files_per_user' => $livesharesAvailable ? (int) ($settings->get('liveshares_max_files_per_user') ?? 100) : null,
                ],
                'auth_providers' => $authProviders,
                'branding' => [
                    'has_custom_logo' => Storage::disk('public')->exists('images/logo.png') || Storage::disk('public')->exists('images/logo.svg'),
                    'has_custom_favicon' => Storage::disk('public')->exists('favicon.png') || Storage::disk('public')->exists('favicon.svg'),
                    'has_custom_backgrounds' => (bool) $settings->get('use_my_backgrounds'),
                    'background_slideshow_speed' => (int) ($settings->get('background_slideshow_speed') ?? 180),
                ],
                'licence' => $settings->get('licence') ?: null,
            ]
        ]);
    }

    /**
     * Get active theme in a native-friendly format
     */
    public function getTheme(): JsonResponse
    {
        $theme = Theme::where('active', true)->first();
        
        if (!$theme) {
            return response()->json([
                'status' => 'error',
                'code' => 'THEME_NOT_FOUND',
                'message' => 'No active theme found'
            ], 404);
        }

        // Convert theme to native-friendly format (default to empty array if null)
        // Cast to array since JSON may return stdClass
        $themeData = (array) ($theme->theme ?? []);
        
        // Map CSS variable format to native-friendly keys
        $nativeTheme = $this->convertThemeToNativeFormat($themeData);

        return response()->json([
            'status' => 'success',
            'data' => [
                'name' => $theme->name,
                'category' => $theme->category,
                'theme' => $nativeTheme,
                'raw' => $themeData, // Include raw format for apps that prefer CSS variables
            ]
        ]);
    }

    /**
     * Convert CSS variable theme format to native-friendly format
     */
    private function convertThemeToNativeFormat(array $themeData): array
    {
        $native = [];
        
        foreach ($themeData as $key => $value) {
            // Convert --color-primary to colorPrimary format
            $nativeKey = $this->cssVarToNativeKey($key);
            $native[$nativeKey] = $value;
        }

        return $native;
    }

    /**
     * Convert CSS variable name to native key format
     * e.g., --color-primary -> colorPrimary
     */
    private function cssVarToNativeKey(string $cssVar): string
    {
        // Remove leading dashes
        $key = ltrim($cssVar, '-');
        
        // Convert kebab-case to camelCase
        $key = lcfirst(str_replace(' ', '', ucwords(str_replace('-', ' ', $key))));
        
        return $key;
    }

    /**
     * Calculate liveshare max size in bytes from settings
     */
    private function getLiveshareMaxSizeBytes(SettingsService $settings): int
    {
        $maxSize = (int) ($settings->get('liveshares_max_size') ?? 5);
        $unit = $settings->get('liveshares_max_size_unit') ?? 'GB';
        $multiplier = match (strtoupper($unit)) {
            'KB' => 1024,
            'MB' => 1024 * 1024,
            'GB' => 1024 * 1024 * 1024,
            'TB' => 1024 * 1024 * 1024 * 1024,
            default => 1024 * 1024 * 1024,
        };
        return $maxSize * $multiplier;
    }

    /**
     * Format bytes into a human-readable string
     */
    private function formatBytes(?int $bytes): ?string
    {
        if ($bytes === null) {
            return null;
        }

        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = 0;
        $value = $bytes;

        while ($value >= 1024 && $i < count($units) - 1) {
            $value /= 1024;
            $i++;
        }

        // Remove trailing zeros and unnecessary decimal point
        $formatted = rtrim(rtrim(number_format($value, 2), '0'), '.');

        return $formatted . ' ' . $units[$i];
    }
}
