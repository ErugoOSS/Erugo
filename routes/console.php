<?php

use Illuminate\Support\Facades\Schedule;
use App\Jobs\cleanExpiredShares;
use App\Jobs\maintainDb;
use App\Jobs\sendExpiryWarningEmails;
use App\Jobs\sendExpiredWarningEmails;
use App\Jobs\sendDeletionWarningEmails;
use App\Jobs\pruneLogs;
use App\Jobs\updateLegacySharePaths;
use App\Jobs\backUpDatabase;
use App\Jobs\ConvertZippedShares;
use App\Jobs\refreshLicence;
use App\Services\SettingsService;

//daily jobs
Schedule::job(cleanExpiredShares::class)->daily();
Schedule::job(sendExpiryWarningEmails::class)->daily();
Schedule::job(sendDeletionWarningEmails::class)->daily();
Schedule::job(maintainDb::class)->daily();
Schedule::job(pruneLogs::class)->daily();
Schedule::job(backUpDatabase::class)->daily();
//hourly jobs
Schedule::job(sendExpiredWarningEmails::class)->hourly();
// Unpacks shares still stored as a zip from before zips were written on
// download. Once there are none left this only looks and stops.
Schedule::job(ConvertZippedShares::class)->hourly();
// Only calls erugo.app when a licence key is saved and a fetch is due.
Schedule::job(refreshLicence::class)->hourly();
//manually run jobs
Artisan::command('clean-expired-shares', function () {
    cleanExpiredShares::dispatch();
})->purpose('Clean expired shares');

Artisan::command('send-expiry-warning', function () {
    sendExpiryWarningEmails::dispatch();
})->purpose('Send expiry warning emails');

Artisan::command('send-expired-warning', function () {
    sendExpiredWarningEmails::dispatch();
})->purpose('Send expired warning emails');

Artisan::command('send-deletion-warning', function () {
    sendDeletionWarningEmails::dispatch();
})->purpose('Send deletion warning emails');

Artisan::command('maintain-db', function () {
    maintainDb::dispatch();
})->purpose('Maintain the database');

Artisan::command('prune-logs', function () {
    pruneLogs::dispatch();
})->purpose('Prune logs');

Artisan::command('update-legacy-share-paths', function () {
    updateLegacySharePaths::dispatch();
})->purpose('Update legacy share paths');

Artisan::command('back-up-database', function () {
    backUpDatabase::dispatch();
})->purpose('Back up the database');

Artisan::command('convert-zipped-shares', function () {
    ConvertZippedShares::dispatch();
})->purpose('Unpack shares that are still stored as a zip');

Artisan::command('refresh-licence', function () {
    $licence = app(\App\Services\LicenceService::class);
    if (!$licence->hasKey()) {
        $this->info('No licence key is saved.');
        return 0;
    }
    $licence->refresh();
    $status = $licence->status();
    if ($status['error']) {
        $this->error('Licence not refreshed: ' . ($status['message'] ?: $status['error']));
        return 1;
    }
    $this->info('Licence refreshed. It runs until ' . $status['expires_at'] . '.');
    return 0;
})->purpose('Fetch the Pro app licence from erugo.app now');

Artisan::command('clear-settings-cache', function () {
    app(SettingsService::class)->clearCache();
    $this->info('Settings cache cleared.');
})->purpose('Clear the settings cache');

// For someone who lost their phone and recovery codes, when no admin can
// sign in to do it from the users list:
// docker compose exec erugo php artisan reset-two-factor user@example.com
Artisan::command('reset-two-factor {email}', function (string $email) {
    $user = \App\Models\User::where('email', \App\Models\User::normalizeEmail($email))->first();
    if (!$user) {
        $this->error('No user with that email.');
        return 1;
    }
    app(\App\Services\TwoFactor::class)->disableAll($user);
    $this->info('Two-factor authentication turned off for ' . $user->email . '.');
    return 0;
})->purpose('Turn off two-factor authentication for a user (authenticator app, passkeys and recovery codes)');

Artisan::command('scan-temporary-uploads', function () {
    app(\App\Services\UploadAntivirus::class)->scanPending();
})->purpose('Scan completed private uploads without publishing them');


Artisan::command('recover-upload-publications', function () {
    $result = app(\App\Services\PublicationJournal::class)->recoverAll();
    $this->line(json_encode($result, JSON_THROW_ON_ERROR));
    return $result['errors'] > 0 ? 1 : 0;
})->purpose('Restore interrupted uploads and finish committed publication cleanup');

Schedule::command('recover-upload-publications')->everyMinute()->withoutOverlapping(5);


Artisan::command('check-share-integrity {--limit=1000}', function () {
    $this->line(json_encode(app(\App\Services\OperationalDiagnostics::class)->integrity((int)$this->option('limit')),JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));
})->purpose('Read-only metadata and filesystem integrity sample');
