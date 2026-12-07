<?php

namespace App\Services;

use App\Models\Setting;
use App\Support\ShareLinks;
use Illuminate\Support\Facades\Cache;

class SettingsService
{
  private const CACHE_KEY = 'settings_all';

  /**
   * Get all settings from cache, or load from database if not cached.
   */
  protected function getAllCached(): array
  {
    // memo() keeps the list in memory for the rest of this request or job,
    // so reading several settings doesn't go back to the cache store (a
    // database query, by default) each time.
    return Cache::memo()->rememberForever(self::CACHE_KEY, function () {
      return Setting::pluck('value', 'key')->toArray();
    });
  }

  /**
   * Clear the settings cache. Call this after settings are modified.
   */
  public function clearCache(): void
  {
    Cache::memo()->forget(self::CACHE_KEY);
  }

  public function get($key)
  {
    $settings = $this->getAllCached();
    if (!array_key_exists($key, $settings)) {
      return null;
    }
    return $this->convertToCorrectType($settings[$key]);
  }

  public function convertToCorrectType($value)
  {

    if (is_array($value)) {
      $value = (object)$value;
    }

    if ($value === 'null' || $value === null) {
      return null;
    }
    if ($value === 'true') {
      return true;
    }
    if ($value === 'false') {
      return false;
    }
    if ($value === false) {
      return false;
    }
    if ($value === true) {
      return true;
    }
    if (is_numeric($value)) {
      return (int)$value;
    }
    if (is_float($value)) {
      return (float)$value;
    }
    return $value;
  }

  public function getMany($keys)
  {
    $settings = $this->getAllCached();
    return array_intersect_key($settings, array_flip($keys));
  }

  public function getGlobalViewData()
  {
    $required_keys = [
      'application_name',
      'application_url',
      'login_message',
      'email_template_fallback_text',
    ];

    $data = $this->getMany($required_keys);

    // Where share links in emails start: the share link address if one is
    // set, otherwise the application URL (see App\Support\ShareLinks).
    $data['share_url_base'] = ShareLinks::base();

    return $data;
  }

  public function getMaxUploadSize()
  {
    $max_upload_size = $this->get('max_share_size');
    $max_upload_size_unit = $this->get('max_share_size_unit');
    if ($max_upload_size_unit && $max_upload_size) {
      if ($max_upload_size_unit == 'MB') {
        return $max_upload_size * 1024 * 1024;
      } else if ($max_upload_size_unit == 'GB') {
        return $max_upload_size * 1024 * 1024 * 1024;
      }
    }
    return null;
  }

  /**
   * How many connections the browser may use at once when uploading,
   * between 1 and 8. 1 turns parallel uploads off.
   */
  public function getUploadParallelConnections(): int
  {
    $value = $this->get('upload_parallel_connections');
    if ($value === null || $value === '') {
      return 4;
    }
    return max(1, min(8, (int) $value));
  }

  public function getMailSettings()
  {

    $settings = $this->getMany([
      'smtp_host',
      'smtp_port',
      'smtp_username',
      'smtp_password',
      'smtp_encryption',
      'smtp_sender_address',
      'smtp_sender_name',
    ]);

    return [
      'host' => $settings['smtp_host'],
      'port' => $settings['smtp_port'],
      'username' => $settings['smtp_username'],
      'password' => $settings['smtp_password'],
      'encryption' => $settings['smtp_encryption'],
      'from_address' => $settings['smtp_sender_address'],
      'from_name' => $settings['smtp_sender_name'],
    ];
  }
}
