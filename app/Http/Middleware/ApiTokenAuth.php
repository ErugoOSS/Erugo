<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\ApiTokens;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signs a request to /api/v1 in with a personal API token, and nothing
 * else: a session token (JWT) is refused here, the same way an API token is
 * refused everywhere else.
 *
 * Use as ApiTokenAuth::class, or ApiTokenAuth::class . ':shares:read' to
 * also require a scope.
 */
class ApiTokenAuth
{
    /** Requests a minute for one token. */
    private const PER_TOKEN = 120;

    /** Wrong or missing tokens a minute from one IP address. */
    private const FAILURES_PER_IP = 20;

    public function handle(Request $request, Closure $next, string ...$abilities): Response
    {
        $user = Auth::guard('sanctum')->user();
        $token = $user instanceof User ? $user->currentAccessToken() : null;

        // Only wrong tokens are held to the failure limit. Checking it first
        // would let anyone lock out the valid tokens that share their IP
        // address, which behind a proxy can be all of them.
        if (!$token instanceof PersonalAccessToken) {
            $failuresKey = 'api-token-failures:' . $request->ip();
            if (RateLimiter::tooManyAttempts($failuresKey, self::FAILURES_PER_IP)) {
                return $this->tooMany(RateLimiter::availableIn($failuresKey));
            }
            RateLimiter::hit($failuresKey, 60);

            return $this->error(401, 'INVALID_TOKEN', 'Missing, wrong or expired API token');
        }

        if (!ApiTokens::enabled()) {
            return $this->error(403, 'API_TOKENS_DISABLED', 'API tokens are turned off on this server');
        }

        if ($problem = ApiTokens::accountProblem($user)) {
            return $this->error(403, $problem[0], $problem[1]);
        }

        foreach ($abilities as $ability) {
            if (!$token->can($ability)) {
                return $this->error(403, 'MISSING_SCOPE', "This token does not have the {$ability} scope", [
                    'required_scope' => $ability,
                ]);
            }
        }

        $tokenKey = 'api-token:' . $token->getKey();
        if (RateLimiter::tooManyAttempts($tokenKey, self::PER_TOKEN)) {
            return $this->tooMany(RateLimiter::availableIn($tokenKey));
        }
        RateLimiter::hit($tokenKey, 60);

        // The controllers behind /api/v1 share code with the rest of the
        // app, which asks Auth::user() who is signed in. The default guard
        // stays the JWT one, because that code also uses it to issue tokens.
        Auth::setUser($user);

        return $next($request);
    }

    private function error(int $status, string $code, string $message, array $data = []): Response
    {
        return response()->json(array_filter([
            'status' => 'error',
            'code' => $code,
            'message' => $message,
            'data' => $data,
        ]), $status);
    }

    private function tooMany(int $retryAfter): Response
    {
        return response()->json([
            'status' => 'error',
            'code' => 'TOO_MANY_REQUESTS',
            'message' => "Too many requests. Please try again in {$retryAfter} seconds.",
        ], 429, ['Retry-After' => $retryAfter]);
    }
}
