<?php

namespace App\Http\Middleware;

use App\Services\Captcha;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * When a captcha is on, the request must carry a valid answer in the "captcha"
 * field.
 */
class RequireCaptcha
{
    public function __construct(private Captcha $captcha)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (!$this->captcha->isEnabled() || $this->captcha->verify($request->input('captcha'))) {
            return $next($request);
        }

        return response()->json([
            'status' => 'error',
            'code' => 'CAPTCHA_FAILED',
            'message' => 'Please complete the verification and try again.',
        ], 422);
    }
}
