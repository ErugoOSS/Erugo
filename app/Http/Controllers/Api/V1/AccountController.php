<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\SettingsService;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;

class AccountController extends Controller
{
    /**
     * Who the token belongs to, what it may do, and the limits a client
     * needs to know before it uploads.
     */
    public function me(Request $request, SettingsService $settings)
    {
        $user = $request->user();
        $token = $user->currentAccessToken();

        return response()->json([
            'status' => 'success',
            'message' => 'OK',
            'data' => [
                'user' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                ],
                'token' => [
                    'name' => $token->name,
                    'abilities' => $token->abilities,
                    'expires_at' => $token->expires_at,
                ],
                'limits' => [
                    // Bytes, or null for no limit.
                    'max_share_size' => $settings->getMaxUploadSize(),
                    // The most PHP takes in one POST /shares request. Bigger
                    // files have to go through the resumable upload endpoint.
                    'max_request_size' => (int) UploadedFile::getMaxFilesize(),
                    'max_expiry_days' => $settings->get('max_expiry_time'),
                    'default_expiry_days' => $settings->get('default_expiry_time'),
                ],
                'uploads' => [
                    'tus_endpoint' => ShareData::baseUrl($request) . '/files/',
                ],
            ],
        ]);
    }
}
