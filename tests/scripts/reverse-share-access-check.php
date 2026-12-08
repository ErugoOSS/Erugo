<?php
/** Exercise the real access policy and token helper with simulated framework/JWT inputs. */
namespace App\Http\Controllers { class Controller {} }
namespace App\Http\Controllers\Concerns { trait SendsShareFiles {} }
namespace App\Models {
    class User {
        public static array $users = [];
        public function __construct(public int $id, public bool $active = true, public int $token_version = 0, public bool $admin = false) {}
        public static function find($id) { return self::$users[$id] ?? null; }
    }
    class Share {
        public function __construct(public bool $public, public ?object $invite = null) {}
    }
}
namespace Illuminate\Support\Facades {
    class Auth {
        public static array $payloads = [];
        private string $token;
        public static function setToken($token) { $self = new self; $self->token = $token; return $self; }
        public function getPayload() {
            if (!isset(self::$payloads[$this->token])) throw new \RuntimeException('Invalid, expired or blacklisted token');
            return self::$payloads[$this->token];
        }
        public function user() { throw new \RuntimeException('Private-share access must not depend on cached guard identity'); }
    }
}
namespace App\Services {
    class TwoFactor {
        const VIA_SSO = 'sso'; const VIA_REFRESH = 'refresh';
        public bool $required = false;
        public function needsSetup($user, $via) { return $this->required && $via !== self::VIA_SSO; }
    }
}
namespace {
    use App\Models\User;
    use App\Models\Share;
    use App\Services\TwoFactor;
    use Illuminate\Support\Facades\Auth;
    require __DIR__.'/../../app/Support/AuthTokens.php';
    require getenv('ERUGO_SHARE_CONTROLLER') ?: __DIR__.'/../../app/Http/Controllers/SharesController.php';
    $req = new class { public mixed $token = null; public function cookie($key) { return $this->token; } };
    $twoFactor = new TwoFactor;
    function request() { global $req; return $req; }
    function app($class) { global $twoFactor; return $twoFactor; }
    function config($key) { return 60; }
    $controller = new \App\Http\Controllers\SharesController;
    $method = new \ReflectionMethod($controller, 'checkShareAccess');
    $private = new Share(false, (object)['user_id' => 7]);
    $public = new Share(true);
    User::$users = [7 => new User(7), 8 => new User(8, true, 0, true), 9 => new User(9, false)];
    $payload = ['sub' => 7, 'tv' => 0, 'typ' => 'refresh', 'exp' => 86400, 'iat' => 0];
    Auth::$payloads = [
        'valid' => $payload,
        'legacy' => array_diff_key($payload, ['typ' => 1]),
        'access' => array_replace($payload, ['typ' => 'access', 'exp' => 3600]),
        'other-admin' => array_replace($payload, ['sub' => 8]),
        'inactive' => array_replace($payload, ['sub' => 9]),
        'deleted-user' => array_replace($payload, ['sub' => 10]),
        'revoked' => array_replace($payload, ['tv' => -1]),
        'sso' => array_replace($payload, ['via' => 'sso']),
    ];
    $count = 0;
    function check($actual, $expected, $name) {
        global $count;
        if ($actual !== $expected) throw new \RuntimeException('FAIL: ' . $name);
        echo 'PASS: ' . $name . PHP_EOL; ++$count;
    }
    $access = function ($share, $token) use ($method, $controller, $req) { $req->token = $token; return $method->invoke($controller, $share); };
    check($access($public, null), true, 'public share still works without login');
    check($access($private, 'valid'), true, 'recipient refresh cookie authorizes private share');
    check($access($private, 'legacy'), true, 'pre-upgrade refresh cookie remains valid');
    foreach ([null, '', [], 'invalid', 'expired', 'blacklisted', 'access', 'other-admin', 'inactive', 'deleted-user', 'revoked'] as $token) {
        check($access($private, $token), false, 'deny ' . json_encode($token));
    }
    check($access(new Share(false, (object)['user_id' => 9]), 'inactive'), false, 'inactive intended recipient denied');
    check($access(new Share(false), 'valid'), false, 'missing invite cannot expose private share');
    $twoFactor->required = true;
    check($access($private, 'valid'), false, 'changed MFA policy respected');
    check($access($private, 'sso'), true, 'SSO exemption preserved');
    echo "$count offline policy checks passed (simulated JWT/framework).\n";
}
