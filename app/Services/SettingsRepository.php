<?php

namespace App\Services;

use App\Models\Setting;
use App\Settings\SettingAccess;

class SettingsRepository
{
    public function __construct(
        private SettingsService $settingsService
    ) {}

    /**
     * Get all settings for a group, properly typed.
     */
    public function getGroup(string $group): array
    {
        $settings = Setting::where('group', $group)->get();
        
        $result = [];
        foreach ($settings as $setting) {
            $result[$setting->key] = $this->settingsService->convertToCorrectType($setting->value);
        }
        
        return $result;
    }

    /**
     * Update multiple settings in a group.
     * Only updates keys that are provided - partial updates supported.
     */
    public function updateGroup(string $group, array $data): void
    {
        foreach ($data as $key => $value) {
            $setting = Setting::where('key', $key)->where('group', $group)->first();
            
            if ($setting) {
                // An old password has no use once it's replaced.
                $setting->previous_value = SettingAccess::isSecret($key) ? null : $setting->value;
                $setting->value = $this->convertToString($value);
                $setting->save();
            }
        }
        
        $this->settingsService->clearCache();
    }

    /**
     * Convert a typed value to string for database storage.
     */
    private function convertToString(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_array($value)) {
            return implode(',', $value);
        }
        // Store the text "null" as empty, the same as the web settings save
        // does, so it can't end up as an email sender name.
        if ($value === null || $value === 'null') {
            return '';
        }
        return (string) $value;
    }
}
