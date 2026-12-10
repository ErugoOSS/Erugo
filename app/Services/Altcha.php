<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;

/**
 * Self-hosted ALTCHA proof-of-work challenges (https://altcha.org), no third party.
 *
 * The SHA-256 challenge format: challenge = sha256(salt + number), signed with a
 * key derived from APP_KEY. Challenges expire and each solution is accepted once.
 */
class Altcha
{
    /** The widget tries up to this many numbers: the difficulty. */
    public const SETTING_MAX_NUMBER = 'altcha_max_number';

    public const DEFAULT_MAX_NUMBER = 100000;
    public const MIN_MAX_NUMBER = 1000;
    public const MAX_MAX_NUMBER = 10000000;

    /** Seconds a challenge stays valid. */
    public const TTL = 600;

    private const ALGORITHM = 'SHA-256';

    public function __construct(private SettingsService $settings)
    {
    }

    public function maxNumber(): int
    {
        $value = (int) ($this->settings->get(self::SETTING_MAX_NUMBER) ?? self::DEFAULT_MAX_NUMBER);

        return max(self::MIN_MAX_NUMBER, min(self::MAX_MAX_NUMBER, $value ?: self::DEFAULT_MAX_NUMBER));
    }

    /**
     * @return array{algorithm: string, challenge: string, maxnumber: int, salt: string, signature: string}
     */
    public function createChallenge(?int $now = null): array
    {
        $now ??= time();
        $maxNumber = $this->maxNumber();

        // The expiry is part of the salt, so the hash and the signature cover it.
        $salt = bin2hex(random_bytes(12)) . '?expires=' . ($now + self::TTL);
        $challenge = hash('sha256', $salt . random_int(0, $maxNumber));

        return [
            'algorithm' => self::ALGORITHM,
            'challenge' => $challenge,
            'maxnumber' => $maxNumber,
            'salt' => $salt,
            'signature' => $this->sign($challenge),
        ];
    }

    /**
     * Check a base64 payload sent by the widget. A valid payload is used up:
     * sending it a second time fails.
     */
    public function verify(string $payload, ?int $now = null): bool
    {
        $now ??= time();

        $data = json_decode((string) base64_decode($payload, true), true);
        if (!is_array($data)) {
            return false;
        }

        $algorithm = $data['algorithm'] ?? null;
        $challenge = $data['challenge'] ?? null;
        $number = $data['number'] ?? null;
        $salt = $data['salt'] ?? null;
        $signature = $data['signature'] ?? null;

        if ($algorithm !== self::ALGORITHM || !is_string($challenge) || !is_string($salt)
            || !is_string($signature) || !is_int($number) || $number < 0) {
            return false;
        }

        // The salt has one exact shape. The hash is over salt and number joined
        // together, so a looser one would let digits move from the number into
        // the expiry and keep the same hash.
        if (!preg_match('/^[0-9a-f]{24}\?expires=(\d{10})$/D', $salt, $matches)) {
            return false;
        }

        $expires = (int) $matches[1];
        if ($expires < $now || $expires > $now + self::TTL) {
            return false;
        }

        if (!hash_equals(hash('sha256', $salt . $number), $challenge)
            || !hash_equals($this->sign($challenge), $signature)) {
            return false;
        }

        // Single use: the first request to record the challenge wins.
        return Cache::add('altcha:used:' . $challenge, true, max(1, $expires - $now));
    }

    private function sign(string $challenge): string
    {
        return hash_hmac('sha256', $challenge, hash_hmac('sha256', 'erugo-altcha', (string) config('app.key')));
    }
}
