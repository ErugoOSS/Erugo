<?php

namespace App\Http\Middleware;

use App\Services\Captcha;
use Closure;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * When a captcha is on, the request must carry a valid answer in the "captcha"
 * field. This runs before the route's rate limit (see bootstrap/app.php), so
 * it limits the answers one address can try itself.
 */
class RequireCaptcha
{
    private const ATTEMPTS_PER_MINUTE = 30;

    public function __construct(private Captcha $captcha)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (!$this->captcha->isEnabled()) {
            return $next($request);
        }

        $key = 'captcha:' . $request->ip();
        if (RateLimiter::tooManyAttempts($key, self::ATTEMPTS_PER_MINUTE)) {
            throw new ThrottleRequestsException('Too Many Attempts.', null, [
                'Retry-After' => RateLimiter::availableIn($key),
            ]);
        }
        RateLimiter::hit($key);

        if ($this->captcha->verify($request->input('captcha'))) {
            return $next($request);
        }

        return response()->json([
            'status' => 'error',
            'code' => 'CAPTCHA_FAILED',
            'message' => 'Please complete the verification and try again.',
        ], 422);
    }
}
