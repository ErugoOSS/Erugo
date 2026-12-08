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
// Temp folders with decrypted content that a crash left behind.
Schedule::command('remove-stale-work-folders')->hourly();
// Lock files of share and live share folders that were removed.
Schedule::command('remove-unused-folder-locks')->hourly();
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

// ----- encryption of stored files -----

// Remove the temp folders (erugo_thumb_*, erugo_tag_*) where encrypted files
// are decrypted for thumbnails and auto-tagging, if they are more than an
// hour old: left behind by a process that stopped. Run hourly and when the
// container starts.
Artisan::command('remove-stale-work-folders', function () {
    $removed = \App\Support\WorkFolders::removeStale();
    $this->info("Removed {$removed} stale work folder(s).");
    return 0;
})->purpose('Remove temp folders of decrypted content left behind for more than an hour');

Artisan::command('remove-unused-folder-locks', function () {
    $removed = \App\Support\FolderLock::removeUnused();
    $this->info("Removed {$removed} unused folder lock(s).");
    return 0;
})->purpose('Remove the lock files of share and live share folders that no longer exist');

// encrypt-existing-files and decrypt-files replace stored files with files
// owned by whoever runs them. Run as root on a storage folder owned by
// another user (erugo in the image), they would leave files the web server
// can't read: they have to run as that user (docker compose exec -u erugo).
$wrongStorageUser = static function (): ?string {
    if (!function_exists('posix_geteuid') || posix_geteuid() !== 0) {
        return null;
    }
    $owner = @fileowner(storage_path());
    if ($owner === false || $owner === 0) {
        return null;
    }
    $name = function_exists('posix_getpwuid') ? (posix_getpwuid($owner)['name'] ?? (string) $owner) : (string) $owner;

    return "Running as root, but the storage folder belongs to {$name}: run this as {$name} (docker compose exec -u {$name} app php artisan ...).";
};

Artisan::command('generate-storage-key', function () {
    $this->line(\App\Services\StorageEncryption::generateKey());
    $this->comment('Set it as STORAGE_ENCRYPTION_KEY and keep a copy outside the server: without it, encrypted files cannot be read.');
})->purpose('Generate a key for STORAGE_ENCRYPTION_KEY');

// Encrypt every stored share and live share file, zip and thumbnail that is
// still plain, for instance those stored before encryption was turned on.
// Safe to run while Erugo is running, and again after it stopped half way.
//
// A file that already starts with the magic is taken to be encrypted and is
// left as it is. It is checked against the key (header and first chunk):
// one that fails was encrypted with another key or is damaged, so it is
// reported and the command fails, without touching it. A file stored before
// uploads were wrapped whose content is itself a ciphertext of this key
// passes the check and can't be told from one Erugo encrypted: it is sent
// back decrypted (see StorageEncryption).
Artisan::command('encrypt-existing-files', function () use ($wrongStorageUser) {
    if ($error = $wrongStorageUser()) {
        $this->error($error);
        return 1;
    }
    $encryption = app(\App\Services\StorageEncryption::class);
    if (!$encryption->hasKey()) {
        $this->error('STORAGE_ENCRYPTION_KEY is missing or invalid (expected 32 bytes, base64). Make one with php artisan generate-storage-key.');
        return 1;
    }

    $done = 0;
    $failed = 0;
    $unreadable = 0;
    foreach (\App\Support\StoredShareFiles::everywhere() as $stored) {
        foreach ($stored->staleTemporaryFiles() as $path) {
            // Left behind by a run that stopped; a .dec- one holds decrypted content.
            @unlink($path);
        }

        foreach ($stored->groups() as $names) {
            if (\App\Services\StorageEncryption::isEncrypted($names[0])) {
                try {
                    $encryption->checkReadable($names[0]);
                } catch (\Throwable $e) {
                    $unreadable++;
                    $this->error($names[0] . ': encrypted, but not readable with this key (another key, or damaged): left as it is. ' . $e->getMessage());
                }
                continue;
            }

            try {
                if ($encryption->encryptFile($names[0], array_slice($names, 1)) !== null) {
                    $done++;
                }
            } catch (\Throwable $e) {
                $failed++;
                $this->error($names[0] . ': ' . $e->getMessage());
            }
        }
    }

    \App\Jobs\RecalculatePhysicalStorage::dispatch();

    $this->info("Encrypted {$done} file(s)"
        . ($failed ? ", {$failed} failed" : '')
        . ($unreadable ? ", {$unreadable} encrypted file(s) cannot be read with this key" : '')
        . '.');
    if (!$encryption->isEnabled()) {
        $this->comment('Encryption is turned off in the settings: new shares are not encrypted until it is turned on.');
    }
    return $failed || $unreadable ? 1 : 0;
})->purpose('Encrypt the stored share and live share files that are still plain');

// Decrypt every stored share and live share file, so that
// STORAGE_ENCRYPTION_KEY can be removed. Encryption has to be turned off first, or new files would keep
// being encrypted.
Artisan::command('decrypt-files', function () use ($wrongStorageUser) {
    if ($error = $wrongStorageUser()) {
        $this->error($error);
        return 1;
    }
    $encryption = app(\App\Services\StorageEncryption::class);
    if (!$encryption->hasKey()) {
        $this->error('STORAGE_ENCRYPTION_KEY is missing or invalid (expected 32 bytes, base64): encrypted files cannot be read without it.');
        return 1;
    }
    if ($encryption->isEnabled()) {
        $this->error('Turn encryption off in the settings first, or new files will keep being encrypted.');
        return 1;
    }

    $done = 0;
    $failed = 0;
    $kept = [];
    foreach (\App\Support\StoredShareFiles::everywhere() as $stored) {
        foreach ($stored->staleTemporaryFiles() as $path) {
            @unlink($path);
        }

        foreach ($stored->groups() as $names) {
            if (!\App\Services\StorageEncryption::isEncrypted($names[0])) {
                continue;
            }
            try {
                if ($encryption->decryptFile($names[0], array_slice($names, 1))) {
                    $done++;
                } else {
                    $kept[] = $names[0];
                }
            } catch (\Throwable $e) {
                $failed++;
                $this->error($names[0] . ': ' . $e->getMessage());
            }
        }
    }

    \App\Jobs\RecalculatePhysicalStorage::dispatch();

    $this->info("Decrypted {$done} file(s)" . ($failed ? ", {$failed} failed." : '.'));
    if ($kept) {
        // An uploaded file whose own content looks like an encrypted Erugo
        // file. Decrypted, it would be taken for one of ours.
        $this->warn(count($kept) . ' file(s) stay encrypted because their content looks like an encrypted Erugo file. They need the key: keep it, or delete these shares first.');
        foreach ($kept as $path) {
            $this->line('  ' . $path);
        }
    }
    if ($failed || $kept) {
        $this->warn('Do not remove STORAGE_ENCRYPTION_KEY yet.');
        return 1;
    }
    $this->info('No encrypted share file is left: STORAGE_ENCRYPTION_KEY can be removed.');
    return 0;
})->purpose('Decrypt every encrypted share and live share file (before removing STORAGE_ENCRYPTION_KEY)');
