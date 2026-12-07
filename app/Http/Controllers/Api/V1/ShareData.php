<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Share;
use App\Models\User;
use App\Services\SettingsService;
use Illuminate\Http\Request;

/**
 * How a share looks in /api/v1 responses. The fields are listed one by one
 * so a change to the Share model doesn't change the API by accident.
 */
final class ShareData
{
    /**
     * The address people reach this server at: the application URL from the
     * settings (emails use the same one), or the request's own host.
     */
    public static function baseUrl(Request $request): string
    {
        $configured = app(SettingsService::class)->get('application_url');

        return rtrim(is_string($configured) && $configured !== '' ? $configured : $request->getSchemeAndHttpHost(), '/');
    }

    public static function from(Share $share, Request $request, ?User $user = null): array
    {
        $base = self::baseUrl($request);

        return [
            'id' => $share->id,
            'long_id' => $share->long_id,
            'name' => $share->name,
            'description' => $share->description,
            // The share page, which is the link to hand to people.
            'url' => $base . '/shares/' . $share->long_id,
            // Sends the file itself, or a zip when there are several.
            'download_url' => $base . '/api/shares/' . $share->long_id . '/download',
            'status' => $share->status,
            'expires_at' => $share->expires_at,
            'expired' => (bool) $share->expired,
            'password_protected' => $share->password ? true : false,
            'download_limit' => $share->download_limit,
            'download_count' => (int) $share->download_count,
            'size' => (int) $share->size,
            'file_count' => (int) $share->file_count,
            // True for a share someone else uploaded in answer to your
            // reverse share invite.
            'received' => $user !== null && (int) $share->user_id !== (int) $user->id,
            'created_at' => $share->created_at,
            'files' => $share->files->map(fn ($file) => [
                'id' => $file->id,
                'name' => $file->original_name ?? $file->name,
                'path' => $file->full_path ?: null,
                'size' => (int) $file->size,
                'type' => $file->type,
            ])->values(),
        ];
    }
}
