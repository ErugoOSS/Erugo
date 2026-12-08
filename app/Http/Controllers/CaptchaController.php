<?php

namespace App\Http\Controllers;

use App\Services\Altcha;
use App\Services\Captcha;

class CaptchaController extends Controller
{
    /**
     * A new proof-of-work challenge for the ALTCHA widget.
     */
    public function challenge(Captcha $captcha, Altcha $altcha)
    {
        if ($captcha->provider() !== Captcha::ALTCHA) {
            return response()->json([
                'status' => 'error',
                'message' => 'ALTCHA is not enabled',
            ], 404);
        }

        return response()
            ->json($altcha->createChallenge())
            ->header('Cache-Control', 'no-store');
    }
}
