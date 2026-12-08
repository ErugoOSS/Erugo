<?php

namespace App\Models;

use App\Services\SettingsService;
use Illuminate\Database\Eloquent\Model;

class Setting extends Model
{
    protected $fillable = ['key', 'value', 'previous_value', 'group'];

    // previous_value is only kept for the server's own use. Sending it would
    // leak the old value of a secret setting.
    protected $hidden = ['previous_value'];

    // The settings are cached as one list. Drop it whenever a setting
    // changes, however the change was made.
    protected static function booted(): void
    {
        $forget = fn () => app(SettingsService::class)->clearCache();
        static::saved($forget);
        static::deleted($forget);
    }
}
