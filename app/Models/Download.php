<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Download extends Model
{
    protected $fillable = [
        'share_id',
        'user_id',
        'ip_address',
        'user_agent',
        'file_count',
        'files',
    ];

    protected $casts = [
        'files' => 'array',
    ];

    /** Names kept for a download of some of a share's files; file_count has the real number. */
    public const MAX_FILE_NAMES = 200;

    /**
     * Note which files this download sent. A download of every file keeps no
     * names.
     *
     * @param \Illuminate\Support\Collection<int, File> $files
     */
    public function recordFiles(Share $share, \Illuminate\Support\Collection $files): void
    {
        $everyFile = $files->count() >= $share->files->count();

        $this->forceFill([
            'file_count' => $files->count(),
            'files' => $everyFile
                ? null
                : $files->map(fn (File $file) => ($file->full_path ? trim($file->full_path, '/') . '/' : '') . $file->display_name)->take(self::MAX_FILE_NAMES)->values()->all(),
        ])->save();
    }
    
    public function share()
    {
        return $this->belongsTo(Share::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function scopeByShare($query, $share)
    {
        return $query->where('share_id', $share->id);
    }

    public function scopeByUser($query, $user)
    {
        return $query->where('user_id', $user->id);
    }

    public function scopeByIpAddress($query, $ipAddress)
    {
        return $query->where('ip_address', $ipAddress);
    }

    public function scopeByUserAgent($query, $userAgent)
    {
        return $query->where('user_agent', $userAgent);
    }
    
}
