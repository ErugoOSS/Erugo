<?php

use Illuminate\Support\Facades\Route;
use App\Models\Setting;
use App\Models\User;
use App\Mail\shareDownloadedMail;
use App\Jobs\sendEmail;
use App\Models\Share;
use App\Models\Theme;
use App\Http\Controllers\ExternalAuthController;
use App\Http\Middleware\EnsureLivesharesAvailable;
use App\Services\SettingsService;
use App\Support\Liveshares;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;

if (! function_exists('getSettings')) {
    function getSettings()
    {
        $settingsService = new SettingsService();

        $settings = Setting::whereLike('group', 'ui%')
            ->orWhere('key', 'default_language')
            ->orWhere('key', 'show_language_selector')
            ->orWhere('key', 'allow_reverse_shares')
            ->orWhere('key', 'max_expiry_time')
            ->orWhere('key', 'default_expiry_time')
            ->orWhere('key', 'passkey_login_enabled')
            ->orWhereIn('key', ['captcha_provider', 'turnstile_site_key', 'recaptcha_site_key'])
            ->orWhere('key', 'login_page_mode')
            ->get();

        $settings = $settings->map(function ($setting) use ($settingsService) {
            return [
                'key' => $setting->key,
                'value' => $settingsService->convertToCorrectType($setting->value)
            ];
        });

        $indexedSettings = [];
        foreach ($settings as $setting) {
            $indexedSettings[$setting['key']] = $setting['value'];
        }

        //have we any users in the database?
        $userCount = User::count();
        $indexedSettings['setup_needed'] = $userCount > 0 ? false : true;

        //grab the app url from env
        $appURL = env('APP_URL');
        $indexedSettings['api_url'] = $appURL;

        // Add app version
        $indexedSettings['version'] = config('app.version');

        // Lets the frontend hide live shares when ERUGO_LIVESHARES is off
        $indexedSettings['liveshares_available'] = Liveshares::available();

        // Whether this browser is probably still signed in, so the frontend
        // can wait for its sign-in check instead of showing the login form
        // first. Only a yes/no: the token itself never goes into the page.
        $indexedSettings['session_hint'] = hasUsableRefreshToken();

        return $indexedSettings;
    }
}

if (! function_exists('hasUsableRefreshToken')) {
    /**
     * True when the refresh_token cookie holds a token that's still valid:
     * signed by us, not expired and not blacklisted. This doesn't look up the
     * user, so an account switched off since then still gets true here and
     * the login form once the real check (POST /api/auth/refresh) says no.
     */
    function hasUsableRefreshToken(): bool
    {
        $token = request()->cookie('refresh_token');
        if (! is_string($token) || $token === '') {
            return false;
        }

        try {
            return (bool) JWTAuth::setToken($token)->check();
        } catch (\Throwable $e) {
            return false;
        }
    }
}

Route::get('/', function () {
    $indexedSettings = getSettings();

    //grab the app url from env
    $appURL = env('APP_URL');
    $indexedSettings['api_url'] = $appURL;

    $theme = Theme::where('active', true)->first();


    return view('app', ['settings' => $indexedSettings, 'theme' => $theme]);
});

// Settings pages are drawn by the frontend; any /settings/... path loads the app
Route::get('/settings/{path?}', function () {
    $indexedSettings = getSettings();

    $theme = Theme::where('active', true)->first();

    return view('app', ['settings' => $indexedSettings, 'theme' => $theme]);
})->where('path', '.*');

// The page the mobile app opens in a browser sheet to use a passkey, as the
// second step of signing in or on its own (see App\Services\AppPasskeyHandoff).
Route::get('/auth/app-passkey/{mode?}', function () {
    $indexedSettings = getSettings();
    $theme = Theme::where('active', true)->first();

    return view('app', ['settings' => $indexedSettings, 'theme' => $theme]);
})->where('mode', 'sign-in');

Route::get('/reset-password/{token}', function ($token) {
    $indexedSettings = getSettings();

    $indexedSettings['token'] = $token;

    $theme = Theme::where('active', true)->first();


    return view('app', ['settings' => $indexedSettings, 'theme' => $theme]);
});

Route::get('/shares/{share}', function ($shareId) {
    // Detect CLI tools (curl, wget, etc.) and serve file directly
    $userAgent = request()->userAgent() ?? '';
    $cliPatterns = [
        '/^curl\//i',
        '/^wget\//i',
        '/^libcurl/i',
        '/^Wget/i',
        '/^HTTPie\//i',
    ];
    
    $isCli = false;
    foreach ($cliPatterns as $pattern) {
        if (preg_match($pattern, $userAgent)) {
            $isCli = true;
            break;
        }
    }
    
    if ($isCli) {
        // Serve file directly (curl uses Content-Disposition with -OJ flag)
        $controller = app(\App\Http\Controllers\SharesController::class);
        return $controller->download($shareId);
    }

    $indexedSettings = getSettings();

    $theme = Theme::where('active', true)->first();

    return view('app', ['settings' => $indexedSettings, 'theme' => $theme]);
})->middleware('throttle:share-download');

// Direct download route with filename in URL (for wget compatibility - wget uses URL path for filename)
Route::get('/shares/{share}/{filename}', function ($shareId, $filename) {
    $controller = app(\App\Http\Controllers\SharesController::class);
    return $controller->download($shareId);
})->where('filename', '[^/]+') // Only match single filename, not paths
    ->middleware('throttle:share-download');

// Download specific file from a multi-file share (supports nested paths)
Route::get('/shares/{share}/file/{filepath}', function ($shareId, $filepath) {
    $controller = app(\App\Http\Controllers\SharesController::class);
    return $controller->downloadFile($shareId, $filepath);
})->where('filepath', '.*')->middleware('throttle:share-download');

// Live-share pages 404 unless ERUGO_LIVESHARES is on.
Route::middleware(EnsureLivesharesAvailable::class)->group(function () {
    // Liveshare invite acceptance page
    Route::get('/liveshares/invite/{token}', function ($token) {
        $indexedSettings = getSettings();

        $theme = Theme::where('active', true)->first();

        return view('app', ['settings' => $indexedSettings, 'theme' => $theme]);
    });

    // Liveshare workspace
    Route::get('/liveshares/{liveshare}', function ($liveshareId) {
        $indexedSettings = getSettings();

        $theme = Theme::where('active', true)->first();

        return view('app', ['settings' => $indexedSettings, 'theme' => $theme]);
    });
});

//auth provider login
Route::get('/auth/provider/{provider}/login', [ExternalAuthController::class, 'providerLogin'])
    ->name('social.provider.login');

//auth provider callback
Route::get('/auth/provider/{provider}/callback', [ExternalAuthController::class, 'providerCallback'])
    ->name('social.provider.callback');

//auth provider link account
Route::get('/auth/provider/{provider}/link', [ExternalAuthController::class, 'linkAccount'])
    ->name('social.provider.link');

//auth provider callback for native apps (redirects to custom URL scheme)
Route::get('/auth/provider/{providerUuid}/app-callback', [ExternalAuthController::class, 'appCallback'])
    ->name('social.provider.app-callback');
