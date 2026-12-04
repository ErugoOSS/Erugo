<?php

namespace App\Settings;

enum SettingVisibility: string
{
    case Public = 'public';
    case Admin = 'admin';

    /**
     * Credentials. Admin-only like Admin, and the value is never sent to any
     * client, admins included. The settings API reports only whether one is
     * stored, and a save leaves it alone unless the request sets a new value
     * or asks for it to be cleared.
     */
    case Secret = 'secret';
}
