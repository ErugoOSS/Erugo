<?php

namespace Tests\Concerns;

use App\Models\User;
use App\Models\UserPasskey;
use ParagonIE\ConstantTime\Base64UrlSafe;
use Symfony\Component\Uid\Uuid;
use Webauthn\AttestationStatement\AttestationStatementSupportManager;
use Webauthn\AttestationStatement\NoneAttestationStatementSupport;
use Webauthn\CredentialRecord;
use Webauthn\Denormalizer\WebauthnSerializerFactory;
use Webauthn\TrustPath\EmptyTrustPath;

/**
 * A software passkey for tests: a real P-256 key saved for the user, which
 * signs sign-in requests the way a phone or laptop would.
 */
trait MakesPasskeys
{
    /**
     * Save a passkey for the user and return what the "device" needs to sign
     * with it: the credential ID and the private key.
     *
     * @return array{id: string, key: \OpenSSLAsymmetricKey}
     */
    protected function addPasskey(User $user): array
    {
        $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        $ec = openssl_pkey_get_details($key)['ec'];
        $x = str_pad($ec['x'], 32, "\0", STR_PAD_LEFT);
        $y = str_pad($ec['y'], 32, "\0", STR_PAD_LEFT);

        // The public key in COSE form: {1: 2 (EC2), 3: -7 (ES256), -1: 1 (P-256), -2: x, -3: y}
        $cose = "\xa5\x01\x02\x03\x26\x20\x01\x21\x58\x20" . $x . "\x22\x58\x20" . $y;

        $credentialId = random_bytes(16);
        $record = CredentialRecord::create(
            $credentialId,
            'public-key',
            ['internal'],
            'none',
            EmptyTrustPath::create(),
            Uuid::fromString('00000000-0000-0000-0000-000000000000'),
            $cose,
            (string) $user->id,
            0,
        );

        $passkey = new UserPasskey(['name' => 'Laptop']);
        $passkey->user_id = $user->id;
        $passkey->credential_id = Base64UrlSafe::encodeUnpadded($credentialId);
        $passkey->credential_source = $this->serializer()->serialize($record, 'json', ['skip_null_values' => true]);
        $passkey->save();

        return ['id' => $credentialId, 'key' => $key];
    }

    protected function serializer()
    {
        return (new WebauthnSerializerFactory(
            AttestationStatementSupportManager::create([NoneAttestationStatementSupport::create()])
        ))->create();
    }

    /**
     * What navigator.credentials.get() would return after the user picks
     * this passkey and unlocks it.
     */
    protected function sign(array $options, array $device, string $userHandle, bool $verified = true, int $counter = 1): array
    {
        $rpId = $options['options']['rpId'];
        $clientData = json_encode([
            'type' => 'webauthn.get',
            'challenge' => $options['options']['challenge'],
            'origin' => 'https://' . $rpId,
            'crossOrigin' => false,
        ]);
        // Flags: user present, plus user verified when the PIN or biometric was used.
        $flags = $verified ? "\x05" : "\x01";
        $authData = hash('sha256', $rpId, true) . $flags . pack('N', $counter);

        openssl_sign($authData . hash('sha256', $clientData, true), $signature, $device['key'], OPENSSL_ALGO_SHA256);

        $id = Base64UrlSafe::encodeUnpadded($device['id']);

        return [
            'id' => $id,
            'rawId' => $id,
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => Base64UrlSafe::encodeUnpadded($clientData),
                'authenticatorData' => Base64UrlSafe::encodeUnpadded($authData),
                'signature' => Base64UrlSafe::encodeUnpadded($signature),
                'userHandle' => Base64UrlSafe::encodeUnpadded($userHandle),
            ],
            'clientExtensionResults' => [],
        ];
    }
}
