<?php

namespace App\Http\Controllers;

use App\Support\AuthTokens;
use Illuminate\Http\Request;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\GoogleProvider;
use Illuminate\Support\Facades\URL;
use App\Models\User;
use App\AuthProviders\AuthProviderUser;
use Illuminate\Support\Facades\Auth;
use App\Services\SettingsService;
use App\Models\AuthProvider;
use App\Models\UserAuthProvider;
use App\Models\AppAuthState;
use App\Support\AppCallbackScheme;
use App\Support\AuthProviderCallbackUrl;
use Jumbojett\OpenIDConnectClient;

/**
 * Controller for handling social authentication methods
 * Supports Google OAuth and OpenID Connect (OIDC)
 */
class ExternalAuthController extends Controller
{
    /**
     * Settings service for retrieving OAuth configuration
     *
     * @var SettingsService
     */
    private $settings;

    /**
     * Query parameter set on the redirect to the Application URL's login route.
     */
    private const APPLICATION_URL_REDIRECT_MARKER = 'via_application_url';

    /**
     * Get the fully qualified class name for an auth provider
     *
     * @param string $class The provider class name without namespace
     * @return string The fully qualified class name
     */
    private function getProviderClass($class)
    {
        return "App\\AuthProviders\\" . $class . "AuthProvider";
    }

    /**
     * Initialize the controller
     */
    public function __construct()
    {
        // Force HTTPS for all redirect URLs for security
        URL::forceScheme('https');

        // Inject the settings service
        $this->settings = app()->make(SettingsService::class);
    }

    /**
     * Redirect the user to the authentication provider's login page.
     *
     * @param int $providerId The ID of the authentication provider
     * @return \Illuminate\Http\RedirectResponse
     */
    public function providerLogin($providerId)
    {
        // Retrieve the authentication provider by ID
        $provider = $this->getProviderById($providerId);

        if (!$provider) {
            return redirect('/')->with('error', 'Provider not found');
        }

        // The provider sends the browser back to the Application URL, so the
        // flow has to start there too: the state lives in a session cookie
        // that only exists on the address it was set on.
        $onApplicationUrl = $this->sameRouteOnApplicationUrl($provider, 'login');
        if ($onApplicationUrl !== null) {
            return redirect()->away($onApplicationUrl);
        }

        // Instantiate the provider class and redirect to the provider's login page
        $providerClass = $this->instantiateProviderClass($provider);
        return $providerClass->redirect();
    }

    /**
     * The same login or link route on the Application URL when this request
     * came in through another address, or null when the flow can start here.
     *
     * The target is always the configured Application URL plus this route,
     * with https like the callback, so it can't point anywhere else. Behind a proxy that doesn't pass on the
     * original host, the request still looks like another address after the
     * redirect; the marker parameter stops a second redirect so that can't
     * loop.
     *
     * @param AuthProvider $provider The provider model
     * @param string $action 'login' or 'link'
     * @return string|null
     */
    private function sameRouteOnApplicationUrl($provider, $action)
    {
        $request = request();
        if ($request->query(self::APPLICATION_URL_REDIRECT_MARKER)) {
            return null;
        }

        $applicationUrl = AuthProviderCallbackUrl::applicationUrl();
        if ($applicationUrl === null) {
            return null;
        }

        // Compared by host and port only (see hostAndPort()), so http and
        // https on the same address don't cause a redirect.
        $applicationHost = AuthProviderCallbackUrl::hostAndPort($applicationUrl);
        if ($applicationHost === null
            || $applicationHost === AuthProviderCallbackUrl::hostAndPort($request->getSchemeAndHttpHost())) {
            return null;
        }

        $query = $request->query();
        $query[self::APPLICATION_URL_REDIRECT_MARKER] = '1';

        return AuthProviderCallbackUrl::onApplicationUrl('/auth/provider/' . $provider->id . '/' . $action)
            . '?' . http_build_query($query);
    }

    /**
     * Redirect the user to the authentication provider's login page for account linking.
     *
     * @param int $providerId The ID of the authentication provider
     * @return \Illuminate\Http\RedirectResponse
     */
    public function linkAccount($providerId)
    {
        // Like sign-in, linking has to start on the Application URL, where the
        // provider sends the browser back. This comes before the sign-in
        // check: the refresh token cookie belongs to the address it was set
        // on, so someone signed in elsewhere is asked to sign in there.
        $provider = $this->getProviderById($providerId);
        if ($provider) {
            $onApplicationUrl = $this->sameRouteOnApplicationUrl($provider, 'link');
            if ($onApplicationUrl !== null) {
                return redirect()->away($onApplicationUrl);
            }
        }

        // Validate user is authenticated
        $user = $this->getUserFromRefreshToken();
        if (!$user) {
            if (request()->query(self::APPLICATION_URL_REDIRECT_MARKER)) {
                // Sent here from another address, where the user is signed
                // in; the sign-in doesn't carry over, so say what to do.
                $here = AuthProviderCallbackUrl::onApplicationUrl('') ?? url('/');
                return redirect('/')
                    ->with('error', 'Sign in at ' . $here . ', then link the account again in your profile.')
                    ->with('error_key', 'auth.sign_in_here_to_link_accounts');
            }
            return redirect('/')->with('error', 'Authentication failed. Please try again.');
        }

        // Retrieve the authentication provider by ID
        $provider = $this->getProviderById($providerId);
        if (!$provider) {
            return redirect('/')->with('error', 'Provider not found');
        }

        // Set session variables for the linking process
        $this->setLinkingSessionVariables($user->id);

        // Instantiate the provider class and redirect to the provider's login page
        $providerClass = $this->instantiateProviderClass($provider);
        return $providerClass->redirect();
    }

    /**
     * Handle the callback from the authentication provider.
     *
     * @param string $providerUuid The UUID of the authentication provider
     * @return \Illuminate\Http\RedirectResponse
     */
    public function providerCallback($providerUuid)
    {
        // Retrieve the authentication provider by UUID. A provider the admin
        // has switched off can't be used to sign in.
        $provider = AuthProvider::where('uuid', $providerUuid)->where('enabled', true)->first();
        if (!$provider) {
            return redirect('/')->with('error', 'Provider not found');
        }

        // Check if this is an app flow by looking up the state in AppAuthState
        $state = request()->input('state');
        $code = request()->input('code');
        
        if ($state && $code) {
            $authState = AppAuthState::where('state', $state)->first();
            
            if ($authState && !$authState->isExpired() && $authState->provider_id === $provider->id) {
                // This is an app flow - redirect to the native app with the code
                return $this->redirectToApp($authState, $code, $state);
            }
        }

        // Get user information from the provider
        $authProviderUser = $this->getAuthProviderUser($provider);

        // Check if we're linking an account
        $isLinking = session('linkingAccount', false);
        $linkingUserId = session('linkingUserId', null);

        if ($isLinking && $linkingUserId) {
            return $this->handleAccountLinking($provider, $authProviderUser, $linkingUserId);
        }

        // Normal login flow
        return $this->handleNormalLogin($provider, $authProviderUser);
    }

    /**
     * Get provider by ID
     *
     * @param int $providerId The provider ID
     * @return AuthProvider|null
     */
    private function getProviderById($providerId)
    {
        return AuthProvider::where('id', $providerId)->where('enabled', true)->first();
    }

    /**
     * Instantiate the provider class
     *
     * @param AuthProvider $provider The provider model
     * @return object The provider class instance
     */
    private function instantiateProviderClass($provider)
    {
        $class = $this->getProviderClass($provider->provider_class);
        return new $class($provider);
    }

    /**
     * Get user from refresh token in cookie
     *
     * @return User|null
     */
    private function getUserFromRefreshToken()
    {
        $refreshToken = request()->cookie('refresh_token');
        if (!$refreshToken) {
            return null;
        }

        return AuthTokens::userFromRefreshToken(urldecode($refreshToken));
    }

    /**
     * Set session variables for account linking
     *
     * @param int $userId The user ID to link with
     * @return void
     */
    private function setLinkingSessionVariables($userId)
    {
        session(['linkingAccount' => true]);
        session(['linkingUserId' => $userId]);
    }

    /**
     * Get user information from the auth provider
     *
     * @param AuthProvider $provider The provider model
     * @return AuthProviderUser
     */
    private function getAuthProviderUser($provider)
    {
        $class = $this->getProviderClass($provider->provider_class);
        $providerClass = new $class($provider);
        return $providerClass->handleCallback();
    }

    /**
     * Handle account linking process
     *
     * @param AuthProvider $provider The provider model
     * @param AuthProviderUser $authProviderUser The user from the provider
     * @param int $linkingUserId The ID of the user to link with
     * @return \Illuminate\Http\RedirectResponse
     */
    private function handleAccountLinking($provider, $authProviderUser, $linkingUserId)
    {
        // Find the user we're linking to
        $user = User::find($linkingUserId);

        if (!$user) {
            return redirect('/')->with('error', 'User not found');
        }

        // Link the provider to the user
        $this->linkProviderToUser($user, $provider, $authProviderUser);

        // Clear the linking session variables
        session()->forget(['linkingAccount', 'linkingUserId']);

        // Auth as the user automatically
        Auth::login($user);

        return redirect('/')->with('success', 'Account linked successfully');
    }

    /**
     * Handle normal login flow
     *
     * @param AuthProvider $provider The provider model
     * @param AuthProviderUser $authProviderUser The user from the provider
     * @return \Illuminate\Http\RedirectResponse
     */
    private function handleNormalLogin($provider, $authProviderUser)
    {
        // Check if the provider is linked to any user
        $linkedAuth = UserAuthProvider::where('auth_provider_id', $provider->id)
            ->where('provider_user_id', $authProviderUser->sub)
            ->first();

        if ($linkedAuth) {
            return $this->loginWithLinkedAccount($linkedAuth);
        }

        // No linked account found, try to find a user with the same email
        return $this->loginWithEmail($provider, $authProviderUser);
    }

    /**
     * Login with a linked account
     *
     * @param UserAuthProvider $linkedAuth The linked auth provider record
     * @return \Illuminate\Http\RedirectResponse
     */
    private function loginWithLinkedAccount($linkedAuth)
    {
        $user = User::find($linkedAuth->user_id);

        if (!$user) {
            return redirect('/')->with('error', 'User not found');
        }

        return $this->authenticateAndRedirect($user);
    }

    /**
     * Login with email (and link account if found) or create new user if allow_registration is enabled
     *
     * @param AuthProvider $provider The provider model
     * @param AuthProviderUser $authProviderUser The user from the provider
     * @return \Illuminate\Http\RedirectResponse
     */
    private function loginWithEmail($provider, $authProviderUser)
    {
        $user = null;

        $providerEmail = strtolower(trim($authProviderUser->email));

        // If trust_email is enabled, try to find a user with the same email.
        // Only when the provider says it verified the email, or anyone who can
        // set their own address at the provider could sign in as that user.
        if ($provider->trust_email && $authProviderUser->hasVerifiedEmail()) {
            // Skip accounts whose owner changed the email themselves and
            // hasn't proven it yet, or anyone could claim a colleague's
            // address in their profile and catch the colleague's first SSO login.
            $user = User::where('email', $providerEmail)->where('email_unconfirmed', false)->first();
        }

        // If no user found and allow_registration is enabled, create a new user
        if (!$user && $provider->allow_registration) {
            // Check if email is already taken (even if trust_email is off)
            $existingUser = User::where('email', $providerEmail)->first();
            if ($existingUser) {
                return redirect('/')->with('error', 'An account with this email already exists. Please link your account to this provider from your profile settings.');
            }
            $user = $this->createUserFromProvider($authProviderUser);
        }

        // If still no user, return error
        if (!$user) {
            return redirect('/')->with('error', 'Account not found. Please check that you have linked your account to this provider.');
        }

        // Create JWT token
        $token = Auth::login($user);

        if (!$token) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized'
            ], 401);
        }

        // Link the provider to the user since we found them by email
        $this->linkProviderToUser($user, $provider, $authProviderUser);

        return $this->createAuthCookieAndRedirect($user);
    }

    /**
     * Create a new user from auth provider data
     *
     * @param AuthProviderUser $authProviderUser The user data from the provider
     * @return User The newly created user
     */
    private function createUserFromProvider($authProviderUser)
    {
        return User::createAccount([
            'name' => $authProviderUser->name,
            'email' => strtolower(trim($authProviderUser->email)),
            'password' => bcrypt(bin2hex(random_bytes(32))), // Random password since they'll use SSO
        ], [
            'admin' => false,
            'active' => true,
            'must_change_password' => false,
            'is_guest' => false,
            'password_set' => false,
        ]);
    }

    /**
     * Link a provider to a user
     *
     * @param User $user The user model
     * @param AuthProvider $provider The provider model
     * @param AuthProviderUser $authProviderUser The user from the provider
     * @return void
     */
    private function linkProviderToUser($user, $provider, $authProviderUser)
    {
        $user->authProviders()->syncWithoutDetaching([
            $provider->id => [
                'provider_user_id' => $authProviderUser->sub,
                'provider_email' => $authProviderUser->email,
                'provider_data' => json_encode([
                    'name' => $authProviderUser->name,
                    'avatar' => $authProviderUser->avatar ?? null,
                ])
            ]
        ]);
    }

    /**
     * Authenticate user and redirect
     *
     * @param User $user The user to authenticate
     * @return \Illuminate\Http\RedirectResponse
     */
    private function authenticateAndRedirect($user)
    {
        // Create JWT token
        $token = Auth::login($user);

        if (!$token) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized'
            ], 401);
        }

        return $this->createAuthCookieAndRedirect($user);
    }

    /**
     * Create auth cookie and redirect
     *
     * @param User $user The authenticated user
     * @return \Illuminate\Http\RedirectResponse
     */
    private function createAuthCookieAndRedirect($user)
    {
        if (!$user->active) {
            return redirect('/')->with('error', 'Account is not active');
        }

        $refreshMinutes = config('jwt.refresh_token_ttl.web');
        // Marked as SSO, so a two-factor policy doesn't end it at the next refresh.
        $refreshToken = AuthTokens::issueRefreshToken($user, $refreshMinutes, true);

        // Create HTTP-only secure cookie with refresh token
        $cookie = cookie('refresh_token', urlencode($refreshToken), $refreshMinutes, null, null, true, true);

        // Redirect to home with the cookie
        return redirect('/')->withCookie($cookie);
    }

    /**
     * Handle OAuth callback for native apps
     * 
     * This receives the OAuth callback from the provider, looks up the state,
     * and redirects to the native app using the custom URL scheme.
     *
     * @param string $providerUuid The UUID of the authentication provider
     * @return \Illuminate\Http\RedirectResponse|\Illuminate\Http\Response
     */
    public function appCallback($providerUuid)
    {
        $state = request()->input('state');
        $code = request()->input('code');
        $error = request()->input('error');
        $errorDescription = request()->input('error_description');

        // If there's an error from the OAuth provider
        if ($error) {
            return $this->appCallbackError('OAuth error: ' . ($errorDescription ?: $error));
        }

        if (!$state) {
            return $this->appCallbackError('Missing state parameter');
        }

        if (!$code) {
            return $this->appCallbackError('Missing authorization code');
        }

        // Look up the state
        $authState = AppAuthState::where('state', $state)->first();

        if (!$authState) {
            return $this->appCallbackError('Invalid or expired state token');
        }

        if ($authState->isExpired()) {
            $authState->delete();
            return $this->appCallbackError('State token has expired');
        }

        // Verify the provider matches
        $provider = AuthProvider::where('uuid', $providerUuid)->where('enabled', true)->first();
        if (!$provider || $provider->id !== $authState->provider_id) {
            return $this->appCallbackError('Provider mismatch');
        }

        return $this->redirectToApp($authState, $code, $state);
    }

    /**
     * Send the sign-in code back to the native app at
     * <callback_scheme>://auth-callback.
     *
     * The scheme is checked again here, not only when the flow starts, so a
     * state saved before the allowlist existed can't send the code to a
     * website.
     */
    private function redirectToApp(AppAuthState $authState, string $code, string $state)
    {
        if (!AppCallbackScheme::isAllowed($authState->callback_scheme)) {
            $authState->delete();
            return $this->appCallbackError('This app sign-in link is not valid');
        }

        $redirectUrl = strtolower($authState->callback_scheme) . '://auth-callback?' . http_build_query([
            'code' => $code,
            'state' => $state,
        ]);

        return redirect()->away($redirectUrl);
    }

    /**
     * Return an error for app callback errors
     *
     * We can't redirect to the app, so the message is shown as plain text in
     * the sign-in browser. This used to render the shares.failed view, which
     * needs the theme settings and so failed with a 500 every time.
     *
     * @param string $message The error message
     * @return \Illuminate\Http\Response
     */
    private function appCallbackError($message)
    {
        return response($message, 400)
            ->header('Content-Type', 'text/plain; charset=UTF-8')
            ->header('X-Content-Type-Options', 'nosniff');
    }
}
