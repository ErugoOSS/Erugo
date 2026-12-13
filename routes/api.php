<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\UsersController;
use App\Http\Controllers\TwoFactorController;
use App\Http\Middleware\AdminMiddleware as Admin;
use App\Http\Middleware\NoUsersMiddleware as NoUsers;
use App\Http\Middleware\EnsureLivesharesAvailable as LivesharesAvailable;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\SharesController;
use App\Http\Controllers\BackgroundsController;
use App\Services\SettingsService;
use App\Http\Controllers\ThemesController;
use App\Http\Controllers\AuthProvidersController;
use App\Http\Controllers\UploadsController;
use App\Http\Controllers\ReverseSharesController;
use App\Http\Controllers\EmailTemplatesController;
use App\Http\Controllers\TusdHooksController;
use App\Http\Controllers\StatsController;
use App\Http\Controllers\SelfRegistrationController;
use App\Http\Controllers\BackupsController;
use App\Http\Controllers\DiagnosticsController;
use App\Http\Controllers\LivesharesController;

// ----- API for scripts, signed in with a personal API token -----
// These are the only routes a token works on. Everything below takes a
// session token only.
Route::prefix('v1')->group(base_path('routes/api_v1.php'));
// ----- end of the API for scripts -----


//route group for auth
Route::group([], function ($router) {

    Route::post('/setup', [UsersController::class, 'createFirstUser'])
        ->name('users.createFirstUser')
        ->middleware([NoUsers::class, 'throttle:auth-setup']);

    Route::get('/health', function () {
        return response()->json([
            'status' => 'success',
            'message' => 'OK',
            'data' => [
                'max_share_size' => app(SettingsService::class)->getMaxUploadSize(),
                'upload_parallel_connections' => app(SettingsService::class)->getUploadParallelConnections()
            ]
        ]);
    });

    //auth
    Route::group(['prefix' => 'auth'], function ($router) {
        Route::post('login', [AuthController::class, 'login'])->name('auth.login')->middleware('throttle:auth-login');
        Route::post('refresh', [AuthController::class, 'refresh'])->name('auth.refresh');
        Route::post('logout', [AuthController::class, 'logout'])->name('auth.logout');
        Route::post('forgot-password', [AuthController::class, 'forgotPassword'])->name('auth.forgotPassword')->middleware('throttle:auth-forgot-password');
        Route::post('reset-password', [AuthController::class, 'resetPassword'])->name('auth.resetPassword')->middleware('throttle:auth-reset-password');

        //second step of a password sign-in for users with 2FA
        Route::post('two-factor', [AuthController::class, 'twoFactorLogin'])->name('auth.twoFactor')->middleware('throttle:auth-two-factor');
        Route::post('two-factor/passkey/options', [AuthController::class, 'twoFactorPasskeyOptions'])->name('auth.twoFactor.passkeyOptions')->middleware('throttle:auth-two-factor');
        Route::post('two-factor/passkey', [AuthController::class, 'twoFactorPasskeyLogin'])->name('auth.twoFactor.passkey')->middleware('throttle:auth-two-factor');

        //the mobile app's passkey page (/auth/app-passkey)
        Route::post('two-factor/app-passkey/options', [AuthController::class, 'appPasskeyOptions'])->name('auth.twoFactor.appPasskeyOptions')->middleware('throttle:auth-two-factor');
        Route::post('two-factor/app-passkey', [AuthController::class, 'appPasskeyAnswer'])->name('auth.twoFactor.appPasskey')->middleware('throttle:auth-two-factor');

        //sign in with just a passkey, when an admin has turned it on
        Route::post('passkey/options', [AuthController::class, 'passkeyLoginOptions'])->name('auth.passkey.options')->middleware('throttle:auth-two-factor');
        Route::post('passkey/login', [AuthController::class, 'passkeyLogin'])->name('auth.passkey.login')->middleware('throttle:auth-two-factor');

        //first-time setup for users the admin policy requires to have 2FA.
        //Only the setup token from the password step works here.
        Route::post('two-factor/setup/totp', [AuthController::class, 'twoFactorSetupTotp'])->name('auth.twoFactor.setupTotp')->middleware('throttle:auth-two-factor');
        Route::post('two-factor/setup/totp/confirm', [AuthController::class, 'twoFactorSetupTotpConfirm'])->name('auth.twoFactor.setupTotpConfirm')->middleware('throttle:auth-two-factor');
        Route::post('two-factor/setup/passkey/options', [AuthController::class, 'twoFactorSetupPasskeyOptions'])->name('auth.twoFactor.setupPasskeyOptions')->middleware('throttle:auth-two-factor');
        Route::post('two-factor/setup/passkey', [AuthController::class, 'twoFactorSetupPasskey'])->name('auth.twoFactor.setupPasskey')->middleware('throttle:auth-two-factor');

        // Self-registration routes
        Route::post('register', [SelfRegistrationController::class, 'register'])->name('auth.register')->middleware('throttle:auth-register');
        Route::post('verify-email', [SelfRegistrationController::class, 'verifyEmail'])->name('auth.verifyEmail')->middleware('throttle:auth-verify-email');
        Route::post('resend-verification', [SelfRegistrationController::class, 'resendCode'])->name('auth.resendVerification')->middleware('throttle:auth-resend-verification');
        Route::get('registration-settings', [SelfRegistrationController::class, 'getSettings'])->name('auth.registrationSettings');
    });

    //manage my profile [auth]
    Route::group(['prefix' => 'users/me', 'middleware' => ['auth']], function ($router) {
        Route::get('/', [UsersController::class, 'me'])->name('profile.view');
        Route::put('/', [UsersController::class, 'updateMe'])->name('profile.update');
        Route::put('/preferences', [UsersController::class, 'updateMyPreferences'])->name('profile.preferences');
        Route::delete('/providers/{providerId}', [UsersController::class, 'unlinkProvider'])->name('profile.unlinkProvider');

        //two-factor authentication. Changes need the current password.
        Route::get('/two-factor', [TwoFactorController::class, 'status'])->name('profile.twoFactor.status');
        Route::group(['prefix' => 'two-factor', 'middleware' => 'throttle:10,1'], function ($router) {
            Route::post('/totp/setup', [TwoFactorController::class, 'totpSetup'])->name('profile.twoFactor.totpSetup');
            Route::post('/totp/confirm', [TwoFactorController::class, 'totpConfirm'])->name('profile.twoFactor.totpConfirm');
            Route::delete('/totp', [TwoFactorController::class, 'totpDisable'])->name('profile.twoFactor.totpDisable');
            Route::post('/recovery-codes', [TwoFactorController::class, 'regenerateRecoveryCodes'])->name('profile.twoFactor.recoveryCodes');
            Route::post('/passkeys/options', [TwoFactorController::class, 'passkeyOptions'])->name('profile.twoFactor.passkeyOptions');
            Route::post('/passkeys', [TwoFactorController::class, 'passkeyRegister'])->name('profile.twoFactor.passkeyRegister');
            Route::delete('/passkeys/{id}', [TwoFactorController::class, 'passkeyDelete'])->whereNumber('id')->name('profile.twoFactor.passkeyDelete');
        });
    });

    // ----- personal API tokens -----
    //manage my API tokens [auth]. A token can't be used here, so a leaked
    //token can't make more tokens.
    Route::group(['prefix' => 'users/me/api-tokens', 'middleware' => ['auth']], function ($router) {
        Route::get('/', [\App\Http\Controllers\ApiTokensController::class, 'index'])->name('profile.apiTokens.index');
        Route::post('/', [\App\Http\Controllers\ApiTokensController::class, 'store'])->middleware('throttle:10,1')->name('profile.apiTokens.store');
        Route::delete('/{id}', [\App\Http\Controllers\ApiTokensController::class, 'destroy'])->whereNumber('id')->name('profile.apiTokens.destroy');
    });
    //revoke all of a user's API tokens [auth, admin]
    Route::delete('/users/{id}/api-tokens', [\App\Http\Controllers\ApiTokensController::class, 'adminRevokeAll'])
        ->whereNumber('id')
        ->middleware(['auth', Admin::class])
        ->name('users.revokeApiTokens');
    // ----- end of personal API tokens -----

    //manage users [auth, admin]
    Route::group(['prefix' => 'users', 'middleware' => ['auth', Admin::class]], function ($router) {

        //create a new user
        Route::post('/', [UsersController::class, 'create'])->name('users.create');

        //get all users
        Route::get('/', [UsersController::class, 'index'])->name('users.index');

        //update a user
        Route::put('/{id}', [UsersController::class, 'update'])->name('users.update');

        //delete a user
        Route::delete('/{id}', [UsersController::class, 'delete'])->name('users.delete');

        //force reset a user's password
        Route::post('/{id}/force-reset-password', [UsersController::class, 'forceResetPassword'])->name('users.forceResetPassword');

        //activate an account, or send its owner a new verification code
        Route::post('/{id}/activate', [UsersController::class, 'activate'])->name('users.activate');
        Route::post('/{id}/resend-activation', [UsersController::class, 'resendActivation'])->name('users.resendActivation');

        //turn off every second factor of a user who lost their device
        Route::delete('/{id}/two-factor', [TwoFactorController::class, 'adminReset'])->whereNumber('id')->name('users.resetTwoFactor');
    });


    //manage settings [auth, admin]
    Route::group(['prefix' => 'settings', 'middleware' => ['auth', Admin::class]], function ($router) {
        //create or update a setting
        Route::put('/', [SettingsController::class, 'write'])->name('settings.write');
        Route::post('/logo', [SettingsController::class, 'writeLogo'])->name('settings.writeLogo');
        Route::delete('/logo', [SettingsController::class, 'deleteLogo'])->name('settings.deleteLogo');
        //favicon management
        Route::post('/favicon', [SettingsController::class, 'writeFavicon'])->name('settings.writeFavicon');
        Route::delete('/favicon', [SettingsController::class, 'deleteFavicon'])->name('settings.deleteFavicon');
        Route::get('/favicon/status', [SettingsController::class, 'hasFavicon'])->name('settings.hasFavicon');
        //reverse proxy configuration status (must precede the /settings/{key} route)
        Route::get('/proxy-status', [SettingsController::class, 'proxyStatus'])->name('settings.proxyStatus');
        //pro app licence: what the last fetch from erugo.app came back with, and fetch again now
        Route::get('/licence-status', [SettingsController::class, 'licenceStatus'])->name('settings.licenceStatus');
        Route::post('/licence-refresh', [SettingsController::class, 'refreshLicence'])->middleware('throttle:10,1')->name('settings.refreshLicence');
        //list background images
        Route::get('/backgrounds', [BackgroundsController::class, 'list'])->name('backgrounds.list');
        //upload a background image
        Route::post('/backgrounds', [BackgroundsController::class, 'upload'])->name('backgrounds.upload');
        //delete a background image
        Route::delete('/backgrounds/{file}', [BackgroundsController::class, 'delete'])->name('backgrounds.delete');
    });

    //system stats [auth, admin]
    Route::group(['prefix' => 'stats', 'middleware' => ['auth', Admin::class]], function ($router) {
        Route::get('/', [StatsController::class, 'getStats'])->name('stats.get');
        Route::get('/system-info', [StatsController::class, 'getSystemInfo'])->name('stats.systemInfo');
        Route::post('/diagnostics', [DiagnosticsController::class, 'generate'])
            ->name('stats.diagnostics')
            ->middleware('throttle:diagnostics');
    });

    //read settings [auth]
    Route::group(['prefix' => 'settings', 'middleware' => ['auth']], function ($router) {
        //read a setting by its key
        Route::get('/{key}', [SettingsController::class, 'read'])->name('settings.read');
        //read settings by their group
        Route::get('/group/{group}', [SettingsController::class, 'readGroup'])->name('settings.readGroup');
    });

    //manage shares [auth]
    Route::group(['prefix' => 'shares', 'middleware' => ['auth']], function ($router) {
        //get my shares
        Route::get('/', [SharesController::class, 'myShares'])->name('shares.myShares');

        //expire a share
        Route::post('/{id}/expire', [SharesController::class, 'expire'])->name('shares.expire');

        //change a share's name and message, rename one of its files
        Route::post('/{id}/details', [SharesController::class, 'updateDetails'])->whereNumber('id')->name('shares.updateDetails');
        Route::post('/{id}/files/{fileId}/rename', [SharesController::class, 'renameFile'])->whereNumber(['id', 'fileId'])->name('shares.renameFile');

        //extend a share
        Route::post('/{id}/extend', [SharesController::class, 'extend'])->name('shares.extend');

        //set download limit
        Route::post('/{id}/set-download-limit', [SharesController::class, 'setDownloadLimit'])->name('shares.setDownloadLimit');

        //prune expired shares
        Route::post('/prune-expired', [SharesController::class, 'pruneExpiredShares'])->name('shares.pruneExpired');

        //request early deletion of a share (user or admin)
        Route::post('/{id}/request-deletion', [SharesController::class, 'requestDeletion'])->name('shares.requestDeletion');

        //undo a pending deletion request
        Route::post('/{id}/undo-deletion', [SharesController::class, 'undoDeletion'])->name('shares.undoDeletion');

        //permanently remove the DB record of a deleted share (owner or admin)
        Route::delete('/{id}', [SharesController::class, 'purgeShare'])->name('shares.purge');

        //add files to existing share (multi-file)
        Route::post('/{id}/add-files', [UploadsController::class, 'addFilesToShare'])->name('shares.addFiles');

        //replace the single file in a single-file share
        Route::post('/{id}/replace-file', [UploadsController::class, 'replaceShareFile'])->name('shares.replaceFile');

        //clone a share (hard-links files, preserves storage_id)
        Route::post('/{id}/clone', [SharesController::class, 'cloneShare'])->name('shares.clone');
    });

    //all shares [auth, admin]
    Route::group(['prefix' => 'shares', 'middleware' => ['auth', Admin::class]], function ($router) {
        //get all shares (admin only)
        Route::get('/all', [SharesController::class, 'allShares'])->name('shares.allShares');

        //immediately delete a share's files (admin only, requires typed confirmation)
        Route::post('/{id}/delete-immediately', [SharesController::class, 'deleteImmediately'])->name('shares.deleteImmediately');
    });

    //manage themes [auth, admin]
    Route::group(['prefix' => 'themes', 'middleware' => ['auth', Admin::class]], function ($router) {
        Route::post('/', [ThemesController::class, 'saveTheme'])->name('themes.save');
        Route::get('/', [ThemesController::class, 'getThemes'])->name('themes.list');
        Route::delete('/', [ThemesController::class, 'deleteTheme'])->name('themes.delete');
        Route::post('/set-active', [ThemesController::class, 'setActiveTheme'])->name('themes.setActive');
        Route::post('/install', [ThemesController::class, 'installCustomTheme'])->name('themes.install');
    });

    //manage auth providers [auth, admin]
    Route::group(['prefix' => 'auth-providers', 'middleware' => ['auth', Admin::class]], function ($router) {
        Route::get('/', [AuthProvidersController::class, 'index'])->name('auth-providers.index');
        Route::get('/available-types', [AuthProvidersController::class, 'listAvailableProviderTypes'])->name('auth-providers.listAvailableProviderTypes');
        Route::post('/', [AuthProvidersController::class, 'create'])->name('auth-providers.create');
        Route::put('/{id}', [AuthProvidersController::class, 'update'])->name('auth-providers.update');
        Route::delete('/{id}', [AuthProvidersController::class, 'delete'])->name('auth-providers.delete');
        Route::get('/{uuid}/callback-url', [AuthProvidersController::class, 'getCallbackUrl'])->name('auth-providers.getCallbackUrl');
    });

    //manage email templates [auth, admin]
    Route::group(['prefix' => 'email-templates', 'middleware' => ['auth', Admin::class]], function ($router) {
        Route::get('/', [EmailTemplatesController::class, 'index'])->name('email-templates.index');
        Route::put('/', [EmailTemplatesController::class, 'update'])->name('email-templates.update');
    });

    //manage database backups [auth, admin]
    Route::group(['prefix' => 'backups', 'middleware' => ['auth', Admin::class]], function ($router) {
        Route::get('/', [BackupsController::class, 'index'])->name('backups.index');
        Route::post('/', [BackupsController::class, 'create'])->name('backups.create');
        Route::get('/{filename}/download', [BackupsController::class, 'download'])->name('backups.download');
        Route::delete('/{filename}', [BackupsController::class, 'delete'])->name('backups.delete');
    });

    //manage reverse shares [auth]
    Route::group(['prefix' => 'reverse-shares', 'middleware' => ['auth']], function ($router) {
        Route::post('/invite', [ReverseSharesController::class, 'createInvite'])->name('reverse-shares.createInvite');
        // Accept invite by ID (for existing users who must log in first)
        Route::post('/accept-by-id', [AuthController::class, 'acceptReverseShareInviteById'])->name('reverse-shares.acceptInviteById');
    });

    //accept a reverse share invite [public] (for guests with token)
    Route::group(['prefix' => 'reverse-shares'], function ($router) {
        Route::post('/accept', [AuthController::class, 'acceptReverseShareInvite'])->name('reverse-shares.acceptInvite');
    });

    //read auth providers [public]
    Route::get('/available-auth-providers', [AuthProvidersController::class, 'list'])->name('auth-providers.list');

    //read active theme [public]
    Route::get('/themes/active', [ThemesController::class, 'getActiveTheme'])->name('themes.getActive');

    //read shares [public]
    Route::get('/shares/{share}', [SharesController::class, 'read'])->name('shares.read')->middleware('throttle:share-lookup');

    //download shares [public]
    Route::match(['GET', 'POST'], '/shares/{share}/download', [SharesController::class, 'download'])->name('shares.download')->middleware('throttle:share-download');
    
    //download specific file from share [public] - filepath can include nested directories
    Route::match(['GET', 'POST'], '/shares/{share}/download/file/{filepath}', [SharesController::class, 'downloadFile'])
        ->where('filepath', '.*')
        ->name('shares.downloadFile')
        ->middleware('throttle:share-download');

    //thumbnail of a file in a share, for the share page [public]
    //no throttle middleware: a page asks for many at once, and the controller
    //counts wrong share names itself
    Route::get('/shares/{share}/files/{fileId}/thumb', [SharesController::class, 'fileThumbnail'])
        ->whereNumber('fileId')
        ->name('shares.fileThumbnail');

    //use background image [public]
    Route::get('/backgrounds', [BackgroundsController::class, 'list'])->name('backgrounds.list');
    Route::get('/backgrounds/{file}/thumb', [BackgroundsController::class, 'useThumb'])->name('backgrounds.useThumb');
    Route::get('/backgrounds/{file}', [BackgroundsController::class, 'use'])->name('backgrounds.use');

    //serve favicon [public]
    Route::get('/favicon', [SettingsController::class, 'getFavicon'])->name('settings.getFavicon');
});

// ---- Notification channels (webhooks, ntfy, Gotify, Discord, Slack) ----
// Server-wide channels come first so "instance" isn't read as a channel id.
Route::group(['prefix' => 'notification-channels/instance', 'middleware' => ['auth', Admin::class]], function ($router) {
    Route::get('/', [\App\Http\Controllers\NotificationChannelsController::class, 'instanceIndex'])->name('notification-channels.instance.index');
    Route::post('/', [\App\Http\Controllers\NotificationChannelsController::class, 'instanceStore'])->name('notification-channels.instance.store');
    Route::put('/{id}', [\App\Http\Controllers\NotificationChannelsController::class, 'instanceUpdate'])->whereNumber('id')->name('notification-channels.instance.update');
    Route::delete('/{id}', [\App\Http\Controllers\NotificationChannelsController::class, 'instanceDestroy'])->whereNumber('id')->name('notification-channels.instance.destroy');
    Route::post('/{id}/test', [\App\Http\Controllers\NotificationChannelsController::class, 'instanceTest'])->whereNumber('id')->middleware('throttle:10,1')->name('notification-channels.instance.test');
    Route::post('/test-draft', [\App\Http\Controllers\NotificationChannelsController::class, 'instanceTestDraft'])->middleware('throttle:10,1')->name('notification-channels.instance.test-draft');
});

// The signed-in user's own channels
Route::group(['prefix' => 'notification-channels', 'middleware' => ['auth']], function ($router) {
    Route::get('/', [\App\Http\Controllers\NotificationChannelsController::class, 'index'])->name('notification-channels.index');
    Route::post('/', [\App\Http\Controllers\NotificationChannelsController::class, 'store'])->name('notification-channels.store');
    Route::put('/{id}', [\App\Http\Controllers\NotificationChannelsController::class, 'update'])->whereNumber('id')->name('notification-channels.update');
    Route::delete('/{id}', [\App\Http\Controllers\NotificationChannelsController::class, 'destroy'])->whereNumber('id')->name('notification-channels.destroy');
    Route::post('/{id}/test', [\App\Http\Controllers\NotificationChannelsController::class, 'test'])->whereNumber('id')->middleware('throttle:10,1')->name('notification-channels.test');
    Route::post('/test-draft', [\App\Http\Controllers\NotificationChannelsController::class, 'testDraft'])->middleware('throttle:10,1')->name('notification-channels.test-draft');
});
// ---- end of notification channels ----

// Live-share routes 404 unless ERUGO_LIVESHARES is on.
Route::middleware(LivesharesAvailable::class)->group(function () {

    //admin liveshare management [auth, admin] -- must come before wildcard routes
    Route::group(['prefix' => 'liveshares/admin', 'middleware' => ['auth', Admin::class]], function ($router) {
        Route::get('/all', [LivesharesController::class, 'adminListAll'])->name('liveshares.admin.listAll');
        Route::put('/{id}/limits', [LivesharesController::class, 'adminSetLimits'])->name('liveshares.admin.setLimits');
    });

    //manage liveshares [auth]
    Route::group(['prefix' => 'liveshares', 'middleware' => ['auth']], function ($router) {
        Route::get('/', [LivesharesController::class, 'index'])->name('liveshares.index');
        Route::post('/', [LivesharesController::class, 'create'])->name('liveshares.create');
        Route::get('/{longId}', [LivesharesController::class, 'show'])->name('liveshares.show');
        Route::put('/{longId}', [LivesharesController::class, 'update'])->name('liveshares.update');
        Route::delete('/{longId}', [LivesharesController::class, 'destroy'])->name('liveshares.destroy');

        // Members
        Route::get('/{longId}/members', [LivesharesController::class, 'listMembers'])->name('liveshares.members.list');
        Route::post('/{longId}/members', [LivesharesController::class, 'addMember'])->name('liveshares.members.add');
        Route::put('/{longId}/members/{memberId}', [LivesharesController::class, 'updateMember'])->name('liveshares.members.update');
        Route::delete('/{longId}/members/{memberId}', [LivesharesController::class, 'removeMember'])->name('liveshares.members.remove');

        // Files
        Route::get('/{longId}/files', [LivesharesController::class, 'listFiles'])->name('liveshares.files.list');
        Route::post('/{longId}/files', [LivesharesController::class, 'addFiles'])->name('liveshares.files.add');
        Route::delete('/{longId}/files/{fileId}', [LivesharesController::class, 'removeFile'])->name('liveshares.files.remove');

        // Tags
        Route::get('/{longId}/tags', [LivesharesController::class, 'listTags'])->name('liveshares.tags.list');
        Route::post('/{longId}/tags', [LivesharesController::class, 'createTag'])->name('liveshares.tags.create');
        Route::put('/{longId}/tags/{tagId}', [LivesharesController::class, 'updateTag'])->name('liveshares.tags.update');
        Route::delete('/{longId}/tags/{tagId}', [LivesharesController::class, 'deleteTag'])->name('liveshares.tags.delete');

        // Bulk file tags (must come before {fileId} routes)
        Route::post('/{longId}/files/bulk-tag', [LivesharesController::class, 'bulkAddFileTags'])->name('liveshares.files.bulkTag');
        Route::post('/{longId}/files/bulk-untag', [LivesharesController::class, 'bulkRemoveFileTags'])->name('liveshares.files.bulkUntag');

        // File tags
        Route::post('/{longId}/files/{fileId}/tags', [LivesharesController::class, 'addFileTags'])->name('liveshares.files.tags.add');
        Route::delete('/{longId}/files/{fileId}/tags/{tagId}', [LivesharesController::class, 'removeFileTag'])->name('liveshares.files.tags.remove');

        // Invites (owner/manager only)
        Route::post('/{longId}/invites/email', [LivesharesController::class, 'createEmailInvite'])->name('liveshares.invites.createEmail');
        Route::post('/{longId}/invites/link', [LivesharesController::class, 'createLinkInvite'])->name('liveshares.invites.createLink');
        Route::get('/{longId}/invites', [LivesharesController::class, 'listInvites'])->name('liveshares.invites.list');
        Route::delete('/{longId}/invites/{inviteId}', [LivesharesController::class, 'revokeInvite'])->name('liveshares.invites.revoke');
    });

    // Liveshare invite - accept (authenticated)
    Route::post('/liveshares/invite/{token}/accept', [LivesharesController::class, 'acceptInvite'])
        ->middleware('auth')
        ->name('liveshares.invites.accept');

    // Liveshare invite - public endpoints (no auth)
    Route::get('/liveshares/invite/{token}', [LivesharesController::class, 'getInviteInfo'])
        ->name('liveshares.invites.info');
    Route::post('/liveshares/invite/{token}/register', [AuthController::class, 'registerViaInvite'])
        ->middleware('throttle:auth-register')
        ->name('liveshares.invites.register');

    // Liveshare file download (outside auth middleware to allow ?token= query param auth)
    Route::get('/liveshares/{longId}/files/{fileId}/download', [LivesharesController::class, 'downloadFile'])->name('liveshares.files.download');

    // Liveshare bulk download as zip (outside auth middleware to allow ?token= query param auth)
    Route::post('/liveshares/{longId}/files/download', [LivesharesController::class, 'downloadFiles'])->name('liveshares.files.downloadBulk');

    // Liveshare file thumbnail (outside auth middleware to allow ?token= query param auth for <img> src)
    Route::get('/liveshares/{longId}/files/{fileId}/thumb', [LivesharesController::class, 'fileThumbnail'])->name('liveshares.files.thumb');

    // Liveshare avatar (random image thumb; auth via JWT token or invite_token query param)
    Route::get('/liveshares/{longId}/avatar', [LivesharesController::class, 'avatar'])->name('liveshares.avatar');
});

// tusd webhook handler (called by tusd server, not authenticated via middleware)
Route::post('/tusd-hooks', [TusdHooksController::class, 'handleHook'])->name('tusd.hooks');

// Upload routes (now using tusd for actual uploads)
Route::group(['prefix' => 'uploads', 'middleware' => ['auth']], function ($router) {
    // Verify if an upload session is still valid (for tus resume functionality)
    Route::get('/verify/{uploadId}', [UploadsController::class, 'verifyUpload'])->name('uploads.verify');
    // Create a share from uploaded files (after tusd uploads complete)
    Route::post('/create-share-from-uploads', [UploadsController::class, 'createShareFromUploads'])->name('uploads.createShareFromUploads');
});
