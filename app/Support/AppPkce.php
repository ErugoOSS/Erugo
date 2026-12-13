<?php

namespace App\Support;

/**
 * PKCE (RFC 7636) for the app's browser sign-ins: SSO and passkey.
 *
 * The browser hands the sign-in code back to the app through a custom URL
 * scheme like erugo://, and on Android any installed app can claim that
 * scheme. Without PKCE, an app that catches the link can finish the sign-in
 * with the code and state alone. With it, the app sends a code_challenge
 * when it starts and the matching code_verifier when it finishes, and only
 * the app that started knows the verifier.
 *
 * It's optional, so apps that don't send a challenge (the iOS app's browser
 * sheet returns the link to the app itself) work as before. A sign-in that
 * started with a challenge can only finish with its verifier. Only S256 is
 * taken: "plain" would put the verifier itself in the browser's URL.
 */
class AppPkce
{
    /** Validation rules for starting a sign-in. */
    public static function challengeRules(): array
    {
        return [
            // base64url of a SHA-256 hash, without padding: always 43 characters.
            'code_challenge' => ['required_with:code_challenge_method', 'nullable', 'string', 'regex:/^[A-Za-z0-9_-]{43}$/'],
            'code_challenge_method' => ['required_with:code_challenge', 'nullable', 'in:S256'],
        ];
    }

    /** Validation rules for finishing one. */
    public static function verifierRules(): array
    {
        return [
            'code_verifier' => ['nullable', 'string', 'regex:/^[A-Za-z0-9._~-]{43,128}$/'],
        ];
    }

    /**
     * Whether the verifier fits the challenge the sign-in started with. A
     * sign-in that started without one needs none.
     */
    public static function matches(?string $challenge, ?string $verifier): bool
    {
        if ($challenge === null) {
            return true;
        }
        if ($verifier === null) {
            return false;
        }

        $hash = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        return hash_equals($challenge, $hash);
    }
}
