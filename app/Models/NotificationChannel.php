<?php

namespace App\Models;

use App\Services\Notifications\ChannelTypes;
use App\Services\SettingsService;
use Illuminate\Database\Eloquent\Model;

/**
 * Somewhere events are sent over HTTP: a webhook, ntfy, Gotify, Discord or
 * Slack. A channel with no user_id belongs to the whole server, gets every
 * user's events and is managed by admins.
 */
class NotificationChannel extends Model
{
    /** How many channels one user, or the server, can have. */
    public const MAX_PER_OWNER = 20;

    public const SETTING_USER_ENABLED = 'notification_channels_user_enabled';
    public const SETTING_ALLOW_PRIVATE = 'notification_channels_allow_private';

    protected $fillable = [
        'name',
        'type',
        'config',
        'events',
        'enabled',
    ];

    // config never goes out as it is: see toApi().
    protected $hidden = [
        'config',
    ];

    protected function casts(): array
    {
        return [
            'config' => 'encrypted:array',
            'events' => 'array',
            'enabled' => 'boolean',
            'last_sent_at' => 'datetime',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function isInstanceWide(): bool
    {
        return $this->user_id === null;
    }

    /**
     * Channels set up by an admin, for themselves or for the server. These
     * may send to private addresses (ntfy on the LAN is the usual case) and
     * get the full error when a send fails.
     */
    public function isAdminManaged(): bool
    {
        return $this->isInstanceWide() || (bool) $this->user?->admin;
    }

    public function mayTargetPrivateAddresses(): bool
    {
        return $this->isAdminManaged()
            || app(SettingsService::class)->get(self::SETTING_ALLOW_PRIVATE) === true;
    }

    /**
     * False for a channel whose owner isn't allowed channels any more: the
     * admin has turned them off for users, or the account is a guest or
     * restricted one.
     */
    public function ownerMayUseChannels(): bool
    {
        if ($this->isInstanceWide()) {
            return true;
        }

        return $this->user !== null && self::userMayUseChannels($this->user);
    }

    public static function userMayUseChannels(User $user): bool
    {
        if (!$user->active || $user->is_guest || $user->isRestricted()) {
            return false;
        }

        if ($user->admin) {
            return true;
        }

        // On when the setting is true, or isn't there at all. Any other
        // stored value counts as off.
        $value = app(SettingsService::class)->get(self::SETTING_USER_ENABLED);

        return $value === null || $value === true;
    }

    public function subscribesTo(string $event): bool
    {
        return in_array($event, $this->events ?? [], true);
    }

    /**
     * What the API sends. Secret fields are left out of config and listed
     * under secrets as true or false, so the form can say one is saved
     * without ever being sent it.
     */
    public function toApi(): array
    {
        $config = [];
        $secrets = [];
        foreach (ChannelTypes::fields($this->type) as $name => $field) {
            $value = $this->config[$name] ?? null;
            if ($field['secret']) {
                $secrets[$name] = $value !== null && $value !== '';
            } else {
                $config[$name] = $value;
            }
        }

        return [
            'id' => $this->id,
            'scope' => $this->isInstanceWide() ? 'instance' : 'user',
            'name' => $this->name,
            'type' => $this->type,
            'config' => (object) $config,
            'secrets' => (object) $secrets,
            'events' => array_values($this->events ?? []),
            'enabled' => (bool) $this->enabled,
            'last_status' => $this->last_status,
            'last_error' => $this->last_error,
            'last_sent_at' => $this->last_sent_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
