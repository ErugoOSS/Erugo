<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

use App\Mail\shareDeletedWarningMail;
use App\Jobs\sendEmail;
use App\Services\SettingsService;
use App\Services\StorageEncryption;
use App\Services\ZipEntryReader;
use App\Utils\PathGuard;
use Illuminate\Support\Facades\Log;

class Share extends Model
{

  protected $fillable = [
    'user_id',
    'name',
    'description',
    'path',
    'long_id',
    'size',
    'file_count',
    'download_limit',
    'download_count',
    'require_email',
    'expires_at',
    'status',
    'password',
    'deletion_requested_at',
    'deletion_requested_by',
  ];

  protected $casts = [
    'expires_at' => 'datetime',
    'deletes_at' => 'datetime',
    'deletion_requested_at' => 'datetime',
  ];

  protected $appends = [
    'expired',
    'deletes_at',
    'deleted',
    'pending_deletion',
  ];

  protected $hidden = [
    'path',
    'user_id',
    'password',
  ];

  public function files()
  {
    return $this->hasMany(File::class);
  }

  public function getFileCountAttribute()
  {
    // Lists load the files up front, so count those rather than asking the
    // database again for every share.
    if ($this->relationLoaded('files')) {
      return $this->files->count();
    }
    return $this->files()->count();
  }

  public function user()
  {
    return $this->belongsTo(User::class);
  }

  public function invite()
  {
    return $this->belongsTo(ReverseShareInvite::class, 'invite_id');
  }

  /**
   * Statuses where the share link no longer works. A share waiting for
   * deletion is treated exactly like a deleted one.
   */
  public const GONE_STATUSES = ['deleted', 'pending_deletion'];

  public function isGone(): bool
  {
    return in_array($this->status, self::GONE_STATUSES, true);
  }

  /**
   * True once the expiry date has passed. A share with no expiry date
   * (expires_at is NULL, which admins can set) never expires.
   */
  public function isPastExpiry(): bool
  {
    return $this->expires_at !== null && $this->expires_at->isPast();
  }

  function getExpiredAttribute()
  {
    if ($this->expires_at === null) {
      return false; // null = no expiration (admin unlimited)
    }
    return $this->expires_at < now()->addMinutes(1);
  }

  /**
   * Days an expired share's files are kept before cleanup. Read from the
   * cached settings, since this is asked once for every share in a list.
   */
  private static function cleanFilesAfterDays(): int
  {
    $days = (int) app(SettingsService::class)->get('clean_files_after_days');

    return $days > 0 ? $days : 30;
  }

  function getDeletesAtAttribute()
  {
    if ($this->expires_at === null) {
      return null; // no expiration = no scheduled cleanup
    }

    $cleanFilesAfterDays = self::cleanFilesAfterDays();

    return $this->expires_at->addDays($cleanFilesAfterDays);
  }

  function getDeletedAttribute()
  {
    return $this->status == 'deleted';
  }

  function getPendingDeletionAttribute()
  {
    return $this->status === 'pending_deletion';
  }

  public function scopeReadyForCleaning($query)
  {
    $cleanFilesAfterDays = self::cleanFilesAfterDays();

    $deletesAt = now()->subDays($cleanFilesAfterDays);

    return $query->where('expires_at', '<', $deletesAt)->where('status', '!=', 'deleted');
  }


  /**
   * Remove a share folder and everything in it, subfolders included.
   *
   * This only removes directory entries. Cloned shares hard-link their files,
   * and unlink() on one link leaves the other names for that inode alone, so
   * the clone keeps its files. Symlinks are unlinked, never followed.
   */
  private function removeDirectoryRecursively(string $dir): bool
  {
    $items = scandir($dir);
    if ($items === false) {
      return false;
    }

    foreach ($items as $item) {
      if ($item === '.' || $item === '..') continue;
      $path = $dir . DIRECTORY_SEPARATOR . $item;
      if (is_link($path) || !is_dir($path)) {
        if (!unlink($path)) {
          return false;
        }
      } elseif (!$this->removeDirectoryRecursively($path)) {
        return false;
      }
    }

    return rmdir($dir);
  }

  /**
   * Path of a file inside this share's folder, relative to the folder, or
   * null if the stored path could climb out of it.
   */
  private function relativeFilePath(File $file): ?string
  {
    $relative = ($file->full_path ? trim($file->full_path, '/') . '/' : '') . $file->name;
    $parts = explode('/', $relative);
    if ($relative === '' || in_array('..', $parts, true) || in_array('', $parts, true)) {
      return null;
    }
    return $relative;
  }

  /** The folder this share's files are kept in. */
  public function folderPath(): string
  {
    return storage_path('app/shares/' . trim((string) $this->path, '/'));
  }

  /**
   * The zip this share was packed into, if it still has one. Shares used to
   * be zipped when they were uploaded and the loose files thrown away. Now
   * the files stay loose and a zip is written as it's downloaded, so only
   * shares made before that change, and not unpacked yet, have one.
   */
  public function zipPath(): ?string
  {
    if (trim((string) $this->path, '/') === '') {
      return null;
    }
    $zipPath = $this->folderPath() . '.zip';

    return is_file($zipPath) && !is_link($zipPath) ? $zipPath : null;
  }

  /**
   * Put a zipped share's files back in its folder and remove the zip.
   *
   * Paths come from the files table, not from the zip's own entries. Each
   * file is checked against the size and CRC32 the zip recorded for it, and
   * the CRC32 is kept on the file row, which is what lets the share's
   * downloads resume. A clone's files are hard-linked from a share that has
   * them already where possible, as they were before.
   *
   * The zip is only removed once every file is in the folder. Returns false,
   * leaving the zip alone, if a file couldn't be put back. A share with no
   * zip has nothing to unpack and returns true.
   *
   * erugo-security kept the zip encrypted at rest. Its files are read out
   * with ZipEntryReader and each is encrypted again as it is written, so
   * none of them is ever plain on disk. Without STORAGE_ENCRYPTION_KEY such
   * a zip is left as it is. Files out of a plain zip go through
   * StorageEncryption::protectUserFile like an upload.
   */
  public function unpackZip(): bool
  {
    $zipPath = $this->zipPath();
    if ($zipPath === null) {
      return true;
    }

    $folder = $this->folderPath();
    $files = $this->files()->get();
    $encryption = app(StorageEncryption::class);
    $encrypted = StorageEncryption::isEncrypted($zipPath);

    // Both kinds of zip give the same thing for a name: its size and CRC32,
    // and how to write it out.
    if ($encrypted) {
      if (!$encryption->hasKey()) {
        Log::error('Share zip is encrypted and STORAGE_ENCRYPTION_KEY is not set; left as it is', ['share_id' => $this->id]);
        return false;
      }
      try {
        $reader = new ZipEntryReader($encryption->open($zipPath));
      } catch (\Throwable $e) {
        Log::error('Could not open encrypted share zip to unpack it', ['share_id' => $this->id, 'error' => $e->getMessage()]);
        return false;
      }
      $locate = static fn (string $name) => $reader->find($name);
      $extract = fn (array $entry, string $dest) => $this->extractEncryptedZipEntry($reader, $entry, $dest, $encryption);
      $close = static fn () => null;
    } else {
      $zip = new \ZipArchive();
      if ($zip->open($zipPath) !== true) {
        Log::error('Could not open share zip to unpack it', ['share_id' => $this->id]);
        return false;
      }
      $locate = static function (string $name) use ($zip): ?array {
        $index = $zip->locateName($name);
        $stat = $index === false ? false : $zip->statIndex($index);
        return $stat ? ['index' => $index, 'size' => (int) $stat['size'], 'crc' => (int) $stat['crc']] : null;
      };
      $extract = fn (array $entry, string $dest) => $this->extractZipEntry($zip, $entry['index'], $entry, $dest, $encryption);
      $close = static fn () => $zip->close();
    }

    try {
      // Work out what needs doing first, so a share that won't fit is left
      // untouched instead of half unpacked.
      $todo = [];
      $needed = 0;
      foreach ($files as $file) {
        $relative = $this->relativeFilePath($file);
        if ($relative === null) {
          return false;
        }
        $dest = $folder . '/' . $relative;
        if (is_link($dest)) {
          return false;
        }

        try {
          $stat = $locate($relative) ?? $locate($file->name);
        } catch (\Throwable $e) {
          Log::error('Could not read share zip to unpack it', ['share_id' => $this->id, 'error' => $e->getMessage()]);
          return false;
        }

        if (is_file($dest)) {
          continue;
        }
        if ($stat === null) {
          Log::error('Share file is in neither its folder nor its zip', ['share_id' => $this->id, 'file_id' => $file->id]);
          return false;
        }

        $todo[] = [$file, $dest, $stat];
        $needed += $encrypted ? StorageEncryption::encryptedSize($stat['size']) : $stat['size'];
      }

      $free = @disk_free_space(dirname($folder));
      if ($free !== false && $free < $needed + 64 * 1024 * 1024) {
        Log::warning('Not enough free space to unpack share zip', ['share_id' => $this->id, 'needed' => $needed, 'free' => $free]);
        return false;
      }

      if (!is_dir($folder)) {
        mkdir($folder, 0750, true);
      }

      foreach ($todo as [$file, $dest, $stat]) {
        if (!is_dir(dirname($dest))) {
          mkdir(dirname($dest), 0750, true);
        }
        if (!PathGuard::isWithin(dirname($dest), $folder)) {
          return false;
        }

        if (!$this->linkFromSibling($file, $dest, $stat['size'])
          && !$extract($stat, $dest)) {
          Log::error('Could not unpack a file from share zip', ['share_id' => $this->id, 'file_id' => $file->id]);
          return false;
        }

        $file->crc32 = $stat['crc'];
        $file->save();
      }
    } finally {
      $close();
    }

    unlink($zipPath);
    Log::info('Unpacked share zip', ['share_id' => $this->id, 'files' => count($todo)]);

    // A sibling linked just before it was encrypted is still plain here.
    if ($todo && $encryption->isEnabled()) {
      \App\Jobs\EncryptShareFiles::dispatch($this->id);
    }

    return true;
  }

  /**
   * Hard-link $dest to the same file in another share, if one has it. Clones
   * share a storage_id with the file they were cloned from, so this keeps a
   * clone from taking up space of its own.
   *
   * With encryption on, a sibling that is still plain isn't linked: the
   * file is unpacked and encrypted instead, so it isn't left plain here.
   */
  private function linkFromSibling(File $file, string $dest, int $size): bool
  {
    if (!$file->storage_id) {
      return false;
    }
    $encrypt = app(StorageEncryption::class)->isEnabled();

    $siblings = File::where('storage_id', $file->storage_id)
      ->where('id', '!=', $file->id)
      ->whereNotNull('share_id')
      ->with('share')
      ->get();

    foreach ($siblings as $sibling) {
      if (!$sibling->share || $sibling->share->isGone()) {
        continue;
      }
      $source = PathGuard::singleShareFile($sibling->share->folderPath(), $sibling->full_path, $sibling->name);
      if (!$source || ($encrypt && !StorageEncryption::isEncrypted($source))) {
        continue;
      }
      if (StorageEncryption::plainSize($source) === $size && @link($source, $dest)) {
        return true;
      }
    }

    return false;
  }

  /**
   * Write one zip entry to $dest. It's written under a temporary name and
   * only moved into place once its size and CRC32 match what the zip says,
   * and once StorageEncryption::protectUserFile has had it.
   */
  private function extractZipEntry(\ZipArchive $zip, int $index, array $stat, string $dest, StorageEncryption $encryption): bool
  {
    $in = $zip->getStream($zip->getNameIndex($index));
    if (!$in) {
      return false;
    }

    $part = $dest . '.part-' . bin2hex(random_bytes(4));
    $out = @fopen($part, 'xb');
    if (!$out) {
      fclose($in);
      return false;
    }

    $hash = hash_init('crc32b');
    $written = 0;
    $ok = true;
    while (!feof($in)) {
      $bytes = fread($in, 262144);
      if ($bytes === false) {
        $ok = false;
        break;
      }
      if ($bytes === '') {
        continue;
      }
      hash_update($hash, $bytes);
      if (fwrite($out, $bytes) !== strlen($bytes)) {
        $ok = false;
        break;
      }
      $written += strlen($bytes);
    }
    fclose($in);
    fclose($out);

    if (!$ok || $written !== (int) $stat['size'] || hexdec(hash_final($hash)) !== (int) $stat['crc']) {
      @unlink($part);
      return false;
    }

    try {
      $encryption->protectUserFile($part);
    } catch (\Throwable $e) {
      Log::error('Share zip file refused', ['share_id' => $this->id, 'error' => $e->getMessage()]);
      @unlink($part);
      return false;
    }

    if (!rename($part, $dest)) {
      @unlink($part);
      return false;
    }

    return true;
  }

  /**
   * Write one entry of an encrypted zip to $dest, encrypted again as it is
   * written. Moved into place once its size and CRC32 match what the zip
   * says. Whatever the entry holds, even something that looks encrypted,
   * comes back out as it went in.
   *
   * @param array{method: int, compressed: int, size: int, crc: int, offset: int} $entry
   */
  private function extractEncryptedZipEntry(ZipEntryReader $reader, array $entry, string $dest, StorageEncryption $encryption): bool
  {
    $part = $dest . '.part-' . bin2hex(random_bytes(4));
    $hash = hash_init('crc32b');
    $data = (static function () use ($reader, $entry, $hash) {
      foreach ($reader->stream($entry) as $bytes) {
        hash_update($hash, $bytes);
        yield $bytes;
      }
    })();

    try {
      $encryption->writeEncrypted($part, $entry['size'], $data);
    } catch (\Throwable $e) {
      Log::error('Could not unpack a file from encrypted share zip', ['share_id' => $this->id, 'error' => $e->getMessage()]);
      return false;
    }

    if (hexdec(hash_final($hash)) !== $entry['crc'] || !rename($part, $dest)) {
      @unlink($part);
      return false;
    }

    return true;
  }

  public function cleanFiles($disableEmail = false)
  {
    try {
      $sharesRoot = storage_path('app/shares');
      $filePath = trim((string) $this->path, '/');

      // An empty path would point at the shares root and wipe every share.
      if ($filePath === '') {
        Log::error('Refusing to clean share with an empty path', ['share_id' => $this->id]);
        return false;
      }

      $completePath = $sharesRoot . '/' . $filePath;

      if (is_link($completePath)) {
        unlink($completePath);
      } elseif (is_dir($completePath)) {
        $resolved = realpath($completePath);
        if (!PathGuard::isWithin($completePath, $sharesRoot) || $resolved === realpath($sharesRoot)) {
          Log::error('Refusing to clean share folder outside the shares root', ['share_id' => $this->id]);
          return false;
        }
        if (!$this->removeDirectoryRecursively($completePath)) {
          Log::error('Could not remove share folder', ['share_id' => $this->id]);
          return false;
        }
      }
      if (is_file($completePath . '.zip')) {
        unlink($completePath . '.zip');
      }

      // Clean thumbnail cache
      $thumbCachePath = storage_path('app/shares/thumbs/' . $this->id);
      if (is_dir($thumbCachePath)) {
        $thumbFiles = glob($thumbCachePath . '/*');
        foreach ($thumbFiles as $thumbFile) {
          if (is_file($thumbFile)) {
            unlink($thumbFile);
          }
        }
        rmdir($thumbCachePath);
      }

      $this->status = 'deleted';
      $this->save();

      if ($this->invite) {
        $this->invite->delete();
      }

      $settingsService = new SettingsService();

      $shouldSend = $settingsService->get('emails_share_deleted_enabled') ?? true;

      if (!$disableEmail && $shouldSend && $this->user) {
        sendEmail::dispatch($this->user->email, shareDeletedWarningMail::class, ['share' => $this]);
      }

      return true;
    } catch (\Exception $e) {
      return false;
    }
  }
}
