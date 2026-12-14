<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\ApiTokens;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * A user's own personal API tokens: list them, make one, revoke one.
 *
 * These routes take a session only. The token itself is shown once, when
 * it is made, and only its hash is stored.
 */
class ApiTokensController extends Controller
{
    public function index(): JsonResponse
    {
        $user = $this->currentUser();
        if ($user instanceof JsonResponse) {
            return $user;
        }

        return $this->listResponse($user, 'API tokens');
    }

    public function store(Request $request): JsonResponse
    {
        $user = $this->currentUser();
        if ($user instanceof JsonResponse) {
            return $user;
        }

        if (!ApiTokens::enabled()) {
            return $this->error('API_TOKENS_DISABLED', 'API tokens are turned off on this server', 403);
        }

        $validator = Validator::make($request->all(), [
            'name' => ['required', 'string', 'max:100'],
            'abilities' => ['required', 'array', 'min:1'],
            'abilities.*' => ['required', 'string', 'distinct', Rule::in(ApiTokens::ABILITIES)],
            // Empty for a token that doesn't expire.
            'expires_in_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Validation failed',
                'data' => ['errors' => $validator->errors()],
            ], 422);
        }

        // A token outlives the session and skips two-factor, so making one
        // needs the current password, like changing two-factor does. People
        // who only sign in with an external provider have no password to
        // give; for them the session has to be enough.
        if ($user->hasUsablePassword()) {
            $password = (string) $request->input('password', '');
            if ($password === '' || !Hash::check($password, $user->password)) {
                return $this->error('INVALID_PASSWORD', 'Current password is incorrect');
            }
        }

        if ($user->tokens()->count() >= ApiTokens::MAX_PER_USER) {
            return $this->error(
                'TOO_MANY_API_TOKENS',
                'You can have at most ' . ApiTokens::MAX_PER_USER . ' API tokens. Revoke one you no longer use first.'
            );
        }

        $days = $request->input('expires_in_days');
        $token = $user->createToken(
            trim($request->input('name')),
            array_values($request->input('abilities')),
            $days ? now()->addDays((int) $days) : null
        );

        $response = $this->listResponse($user, 'API token created')->getData(true);
        $response['data']['token'] = $this->format($token->accessToken);
        // The only time the token itself leaves the server.
        $response['data']['plain_text_token'] = ApiTokens::plainText($token);

        return response()->json($response, 201);
    }

    public function destroy(int $id): JsonResponse
    {
        $user = $this->currentUser();
        if ($user instanceof JsonResponse) {
            return $user;
        }

        $token = $user->tokens()->where('id', $id)->first();
        if (!$token) {
            return $this->error('API_TOKEN_NOT_FOUND', 'API token not found', 404);
        }

        $token->delete();

        return $this->listResponse($user, 'API token revoked');
    }

    /**
     * Admin: revoke every token of one user, for when they report a leak
     * and can't get to their own account.
     */
    public function adminRevokeAll(int $id): JsonResponse
    {
        $user = User::find($id);
        if (!$user) {
            return $this->error('USER_NOT_FOUND', 'User not found', 404);
        }

        $revoked = $user->tokens()->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'API tokens revoked',
            'data' => ['revoked' => $revoked],
        ]);
    }

    /**
     * Guests (reverse share uploaders) are deleted as soon as they have
     * uploaded, so a token would be no use to them.
     */
    private function currentUser(): User|JsonResponse
    {
        $user = Auth::user();
        if (!$user || $user->is_guest) {
            return $this->error('API_TOKENS_NOT_AVAILABLE', 'API tokens are not available for this account', 403);
        }

        return $user;
    }

    private function listResponse(User $user, string $message): JsonResponse
    {
        return response()->json([
            'status' => 'success',
            'message' => $message,
            'data' => [
                // False when the admin has turned API tokens off. Existing
                // tokens are still listed so they can be revoked.
                'enabled' => ApiTokens::enabled(),
                'max_tokens' => ApiTokens::MAX_PER_USER,
                'password_required' => $user->hasUsablePassword(),
                'abilities' => ApiTokens::ABILITIES,
                'tokens' => $user->tokens()->orderBy('created_at', 'desc')->orderBy('id', 'desc')->get()
                    ->map(fn ($token) => $this->format($token))
                    ->values(),
            ],
        ]);
    }

    private function format($token): array
    {
        return [
            'id' => $token->id,
            'name' => $token->name,
            'abilities' => $token->abilities,
            'created_at' => $token->created_at,
            'last_used_at' => $token->last_used_at,
            'expires_at' => $token->expires_at,
            'expired' => $token->expires_at !== null && $token->expires_at->isPast(),
        ];
    }

    private function error(string $code, string $message, int $status = 422): JsonResponse
    {
        return response()->json([
            'status' => 'error',
            'code' => $code,
            'message' => $message,
        ], $status);
    }
}
