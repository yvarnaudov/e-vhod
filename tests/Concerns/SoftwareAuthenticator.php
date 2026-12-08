<?php

namespace Tests\Concerns;

use OpenSSLAsymmetricKey;

/**
 * A passkey authenticator in software, for tests: an ES256 (P-256) key pair, "none" attestation, real signatures.
 * It answers the server's options the way a phone would, so the whole WebAuthn check of webauthn-lib runs.
 * Its answers have the shape of the browser's `PublicKeyCredential.toJSON()`.
 */
final class SoftwareAuthenticator
{
    public const GOOGLE_PASSWORD_MANAGER = 'ea9b8d66-4d01-1d21-3ce4-b6b48cb575d4'; // gitleaks:allow (public AAGUID of a password manager, not a secret)

    private const UP = 0x01;

    private const UV = 0x04;

    private const BE = 0x08;

    private const BS = 0x10;

    private const AT = 0x40;

    public readonly string $credentialId;

    private OpenSSLAsymmetricKey $key;

    private int $counter = 0;

    public function __construct(private string $aaguid = self::GOOGLE_PASSWORD_MANAGER, private bool $synced = true)
    {
        $this->key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        $this->credentialId = random_bytes(16);
    }

    public static function b64(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    public function encodedId(): string
    {
        return self::b64($this->credentialId);
    }

    /** navigator.credentials.create(); `userPresent: false` is how a password manager answers `mediation: 'conditional'`. */
    public function create(array $options, string $origin, ?string $rpId = null, bool $userVerified = true, bool $userPresent = true): array
    {
        $rpId ??= $options['rp']['id'];
        $clientData = json_encode(['type' => 'webauthn.create', 'challenge' => $options['challenge'], 'origin' => $origin, 'crossOrigin' => false]);

        $details = openssl_pkey_get_details($this->key)['ec'];
        $cose = self::cbor([1 => 2, 3 => -7, -1 => 1, -2 => new CborBytes($details['x']), -3 => new CborBytes($details['y'])]);
        $attested = hex2bin(str_replace('-', '', $this->aaguid)).pack('n', strlen($this->credentialId)).$this->credentialId.$cose;
        $authData = hash('sha256', $rpId, true).chr($this->flags($userVerified, $userPresent) | self::AT).pack('N', $this->counter).$attested;

        $attestation = self::cbor(['fmt' => 'none', 'attStmt' => [], 'authData' => new CborBytes($authData)]);

        return [
            'id' => $this->encodedId(),
            'rawId' => $this->encodedId(),
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => self::b64($clientData),
                'attestationObject' => self::b64($attestation),
                'transports' => ['internal', 'hybrid'],
            ],
            'clientExtensionResults' => (object) [],
            'authenticatorAttachment' => 'platform',
        ];
    }

    /** navigator.credentials.get() */
    public function get(array $options, string $origin, string $userHandle, ?string $rpId = null, bool $userVerified = true): array
    {
        $rpId ??= $options['rpId'];
        $clientData = json_encode(['type' => 'webauthn.get', 'challenge' => $options['challenge'], 'origin' => $origin, 'crossOrigin' => false]);
        $authData = hash('sha256', $rpId, true).chr($this->flags($userVerified)).pack('N', ++$this->counter);

        openssl_sign($authData.hash('sha256', $clientData, true), $signature, $this->key, OPENSSL_ALGO_SHA256); // DER, as ES256 in WebAuthn

        return [
            'id' => $this->encodedId(),
            'rawId' => $this->encodedId(),
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => self::b64($clientData),
                'authenticatorData' => self::b64($authData),
                'signature' => self::b64($signature),
                'userHandle' => self::b64($userHandle),
            ],
            'clientExtensionResults' => (object) [],
            'authenticatorAttachment' => 'platform',
        ];
    }

    private function flags(bool $userVerified, bool $userPresent = true): int
    {
        return ($userPresent ? self::UP : 0) | ($userVerified ? self::UV : 0) | ($this->synced ? self::BE | self::BS : 0);
    }

    /** Just enough CBOR (RFC 8949) for attestation objects and COSE keys: ints, text, bytes, maps. */
    private static function cbor(mixed $value): string
    {
        return match (true) {
            $value instanceof CborBytes => self::head(2, strlen($value->bytes)).$value->bytes,
            is_int($value) => $value >= 0 ? self::head(0, $value) : self::head(1, -1 - $value),
            is_string($value) => self::head(3, strlen($value)).$value,
            is_array($value) => self::head(5, count($value)).implode('', array_map(
                fn ($k, $v) => self::cbor($k).self::cbor($v), array_keys($value), $value,
            )),
        };
    }

    private static function head(int $major, int $length): string
    {
        $type = $major << 5;

        return match (true) {
            $length < 24 => chr($type | $length),
            $length < 0x100 => chr($type | 24).chr($length),
            $length < 0x10000 => chr($type | 25).pack('n', $length),
            default => chr($type | 26).pack('N', $length),
        };
    }
}

/** A CBOR byte string (PHP strings are text otherwise). */
final class CborBytes
{
    public function __construct(public readonly string $bytes) {}
}
