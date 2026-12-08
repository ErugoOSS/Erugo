<?php

namespace App\Auth;

use PHPOpenSourceSaver\JWTAuth\JWTGuard as BaseJwtGuard;

/**
 * The package's JWT guard, plus one check: a token is refused once the
 * user's token_version has moved past the version the token was issued
 * with. That happens on every password change.
 */
class JwtGuard extends BaseJwtGuard
{
    public function user()
    {
        if (null !== $this->user) {
            return $this->user;
        }

        if (
            $this->jwt->setRequest($this->request)->getToken()
            && ($payload = $this->jwt->check(true))
            && $this->validateSubject()
        ) {
            $user = $this->provider->retrieveById($payload['sub']);

            if ($user && \App\Support\AuthTokens::payloadIsCurrent($payload, $user)) {
                $this->setUser($user);
            }

            return $this->user;
        }
    }
}
