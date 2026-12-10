<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use App\Auth\JwtGuard;
use Illuminate\Support\Facades\Auth;
use App\Services\SettingsService;
use Illuminate\Support\Facades\View;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Mail;
use Illuminate\Http\Client\Factory as HttpFactory;
use App\Mail\Transport\MicrosoftGraphTransport;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureAuthRateLimiters();
        $this->registerJwtGuard();

        // Use a view composer for email templates so settings are loaded fresh each time.
        // This is important for queue workers which are long-running processes -
        // View::share() would capture stale values from when the worker started.
        View::composer('emails.*', function ($view) {
            try {
                $settingsService = app(SettingsService::class);
                $settings = $settingsService->getGlobalViewData();
                $view->with('settings', $settings);
            } catch (\Exception $e) {
                // If settings can't be loaded, provide empty defaults
                $view->with('settings', []);
            }
        });

        View::prependLocation(storage_path('templates'));

        $this->registerMicrosoftGraphMailTransport();
    }

    /**
     * Mail::build(['transport' => 'microsoft-graph', ...]) sends through
     * Microsoft 365 with the Graph API. EmailConfigService builds it from the
     * mail settings.
     */
    private function registerMicrosoftGraphMailTransport(): void
    {
        Mail::extend('microsoft-graph', function (array $config) {
            return new MicrosoftGraphTransport(
                trim((string) ($config['tenant_id'] ?? '')),
                trim((string) ($config['client_id'] ?? '')),
                (string) ($config['client_secret'] ?? ''),
                trim((string) ($config['sender'] ?? '')),
                $this->app->make(HttpFactory::class),
                $this->app->make('cache.store'),
            );
        });
    }

    /**
     * The "erugo-jwt" guard is the package's JWT guard plus a token_version
     * check, so a password change signs out every existing session.
     */
    private function registerJwtGuard(): void
    {
        Auth::extend('erugo-jwt', function ($app, $name, array $config) {
            $guard = new JwtGuard(
                $app['tymon.jwt'],
                $app['auth']->createUserProvider($config['provider']),
                $app['request'],
                $app['events']
            );

            $guard->setTTL($config['ttl'] ?? $app->make('config')->get('jwt.ttl'));

            $app->refresh('request', $guard, 'setRequest');

            return $guard;
        });
    }

    /**
     * Named rate limiters shared by web and app auth routes.
     */
    private function configureAuthRateLimiters(): void
    {
        RateLimiter::for('auth-login', function (Request $request) {
            $email = $this->normalizedEmail($request);

            return [
                Limit::perMinute(10)->by('ip:'.$request->ip()),
                Limit::perMinute(10)->by('email:'.$email),
            ];
        });

        // Second step of sign-in. TwoFactor also limits wrong codes per user,
        // across challenges; this one is per IP.
        RateLimiter::for('auth-two-factor', function (Request $request) {
            return Limit::perMinute(20)->by('ip:'.$request->ip());
        });

        RateLimiter::for('auth-forgot-password', function (Request $request) {
            $email = $this->normalizedEmail($request);

            return [
                Limit::perMinutes(5, 5)->by('ip:'.$request->ip()),
                Limit::perMinutes(5, 5)->by('email:'.$email),
            ];
        });

        RateLimiter::for('auth-reset-password', function (Request $request) {
            $email = $this->normalizedEmail($request);

            return [
                Limit::perMinutes(5, 5)->by('ip:'.$request->ip()),
                Limit::perMinutes(5, 5)->by('email:'.$email),
            ];
        });

        RateLimiter::for('auth-register', function (Request $request) {
            return Limit::perMinute(10)->by('ip:'.$request->ip());
        });

        RateLimiter::for('auth-verify-email', function (Request $request) {
            $email = $this->normalizedEmail($request);

            return [
                Limit::perMinutes(15, 10)->by('ip:'.$request->ip()),
                Limit::perMinutes(15, 5)->by('email:'.$email),
            ];
        });

        RateLimiter::for('auth-resend-verification', function (Request $request) {
            $email = $this->normalizedEmail($request);

            return [
                Limit::perMinutes(5, 3)->by('ip:'.$request->ip()),
                Limit::perMinutes(5, 3)->by('email:'.$email),
            ];
        });

        RateLimiter::for('auth-external', function (Request $request) {
            return Limit::perMinute(10)->by('ip:'.$request->ip());
        });

        RateLimiter::for('auth-setup', function (Request $request) {
            return Limit::perMinute(5)->by('ip:'.$request->ip());
        });

        // Public share lookups, so share links can't be found by trying
        // names. Generous enough for someone opening a lot of real links.
        RateLimiter::for('share-lookup', function (Request $request) {
            return Limit::perMinute(60)->by('ip:'.$request->ip());
        });

        // Downloads also show whether a share exists. Higher, because a
        // multi-file share can be downloaded one file at a time.
        RateLimiter::for('share-download', function (Request $request) {
            return Limit::perMinute(300)->by('ip:'.$request->ip());
        });

        // Each diagnostics bundle walks the storage folders and reads the
        // logs, so don't let it be run over and over.
        RateLimiter::for('diagnostics', function (Request $request) {
            return Limit::perMinute(3)->by('user:'.($request->user()?->id ?? $request->ip()));
        });
    }

    private function normalizedEmail(Request $request): string
    {
        return strtolower(trim((string) $request->input('email')));
    }
}
