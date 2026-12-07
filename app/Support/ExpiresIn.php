<?php

namespace App\Support;

use Carbon\Carbon;

/**
 * Reads the short durations the API takes for expires_in: a whole number
 * and a unit, such as 30m, 12h, 7d or 2w.
 */
final class ExpiresIn
{
    private const SECONDS = [
        'm' => 60,
        'h' => 3600,
        'd' => 86400,
        'w' => 604800,
    ];

    /** Ten years, the furthest any share can be pushed out. */
    private const MAX_SECONDS = 3650 * 86400;

    /**
     * The duration in seconds, or null if the text isn't a valid duration.
     */
    public static function seconds(mixed $value): ?int
    {
        if (!is_string($value) && !is_int($value)) {
            return null;
        }

        if (!preg_match('/^\s*(\d{1,6})\s*([mhdw])\s*$/i', (string) $value, $match)) {
            return null;
        }

        $seconds = (int) $match[1] * self::SECONDS[strtolower($match[2])];

        return $seconds >= 60 && $seconds <= self::MAX_SECONDS ? $seconds : null;
    }

    /**
     * The duration added to a date (now, if none is given), or null if the
     * text isn't a valid duration.
     */
    public static function from(mixed $value, ?Carbon $base = null): ?Carbon
    {
        $seconds = self::seconds($value);

        return $seconds === null ? null : ($base ?? Carbon::now())->copy()->addSeconds($seconds);
    }
}
