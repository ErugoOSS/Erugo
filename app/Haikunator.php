<?php
namespace App;

class Haikunator {
    private static array $adjectives = [
        "aged", "ancient", "autumn", "billowing", "bitter", "black", "blue", "bold",
        "broad", "broken", "calm", "cold", "cool", "crimson", "curly", "damp",
        "dark", "dawn", "delicate", "divine", "dry", "empty", "falling", "fancy",
        "flat", "floral", "fragrant", "frosty", "gentle", "green", "hidden", "holy",
        "icy", "jolly", "late", "lingering", "little", "lively", "long", "lucky",
        "misty", "morning", "muddy", "mute", "nameless", "noisy", "odd", "old",
        "orange", "patient", "plain", "polished", "proud", "purple", "quiet", "rapid",
        "raspy", "red", "restless", "rough", "round", "royal", "shiny", "shrill",
        "shy", "silent", "small", "snowy", "soft", "solitary", "sparkling", "spring",
        "square", "steep", "still", "summer", "super", "sweet", "throbbing", "tight",
        "tiny", "twilight", "wandering", "weathered", "white", "wild", "winter", "wispy",
        "withered", "yellow", "young"
    ];

    private static array $nouns = [
        "art", "band", "bar", "base", "bird", "block", "boat", "bonus",
        "bread", "breeze", "brook", "bush", "butterfly", "cake", "cell", "cherry",
        "cloud", "credit", "darkness", "dawn", "dew", "disk", "dream", "dust",
        "feather", "field", "fire", "firefly", "flower", "fog", "forest", "frog",
        "frost", "glade", "glitter", "grass", "hall", "hat", "haze", "heart",
        "hill", "king", "lab", "lake", "leaf", "limit", "math", "meadow",
        "mode", "moon", "morning", "mountain", "mouse", "mud", "night", "paper",
        "pine", "poetry", "pond", "queen", "rain", "recipe", "resonance", "rice",
        "river", "salad", "scene", "sea", "shadow", "shape", "silence", "sky",
        "smoke", "snow", "snowflake", "sound", "star", "sun", "sunset",
        "surf", "term", "thunder", "tooth", "tree", "truth", "union", "unit",
        "violet", "voice", "water", "waterfall", "wave", "wildflower", "wind", "wood"
    ];

    // random_int, not mt_rand: share links are made from these words, and
    // mt_rand's output can be predicted from a few earlier values.
    public static function haikunate(): string {
        $adjective = self::$adjectives[random_int(0, count(self::$adjectives) - 1)];
        $noun = self::$nouns[random_int(0, count(self::$nouns) - 1)];
        return sprintf("%s-%s", $adjective, $noun);
    }

    /**
     * A share link: two word pairs and a short random ending, such as
     * dry-haze-soft-shadow-k3x9p. The words alone give about 2^26 links,
     * few enough to find live shares by guessing. The ending adds 25 bits.
     * It leaves out 0, 1, l and o, which are easy to misread.
     */
    public static function shareId(): string {
        $chars = 'abcdefghijkmnpqrstuvwxyz23456789';
        $suffix = '';
        for ($i = 0; $i < 5; $i++) {
            $suffix .= $chars[random_int(0, strlen($chars) - 1)];
        }
        return self::haikunate() . '-' . self::haikunate() . '-' . $suffix;
    }

    public static function size(): int {
        return count(self::$adjectives) * count(self::$nouns);
    }
}