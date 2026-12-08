<?php

namespace App\Http\Middleware;

use App\Services\Captcha;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The app API takes no captcha. An admin can have these routes refused while a
 * captcha is on, so they can't be used to get around it.
 */
class RefuseAppWhenCaptcha
{
    public function __construct(private Captcha $captcha)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (!$this->captcha->blocksApp()) {
            return $next($request);
        }

        return response()->json([
            'status' => 'error',
            'code' => 'CAPTCHA_APP_BLOCKED',
            'message' => 'This server only allows this from its website.',
        ], 403);
    }
}
