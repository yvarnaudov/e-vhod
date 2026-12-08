<?php

namespace App\Services;

use App\Exceptions\PasskeyException;
use App\Models\Passkey;
use App\Models\User;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;
use ParagonIE\ConstantTime\Base64UrlSafe;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Serializer\SerializerInterface;
use Throwable;
use Webauthn\AttestationStatement\AttestationStatementSupportManager;
use Webauthn\AttestationStatement\NoneAttestationStatementSupport;
use Webauthn\AuthenticatorAssertionResponse;
use Webauthn\AuthenticatorAssertionResponseValidator;
use Webauthn\AuthenticatorAttestationResponse;
use Webauthn\AuthenticatorAttestationResponseValidator;
use Webauthn\AuthenticatorSelectionCriteria;
use Webauthn\CeremonyStep\CeremonyStepManagerFactory;
use Webauthn\CredentialRecord;
use Webauthn\Denormalizer\WebauthnSerializerFactory;
use Webauthn\Exception\WebauthnException;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialDescriptor;
use Webauthn\PublicKeyCredentialParameters;
use Webauthn\PublicKeyCredentialRequestOptions;
use Webauthn\PublicKeyCredentialRpEntity;
use Webauthn\PublicKeyCredentialUserEntity;

/**
 * Passkeys (WebAuthn) on top of web-auth/webauthn-lib: the library does the cryptography, this class the two ceremonies.
 *
 * Each ceremony has two steps. The options (with a random challenge) are made on the server and kept in the session; the browser
 * signs the challenge with the passkey; the answer is checked against exactly those options, once (they are pulled from the session).
 * User verification (fingerprint, face, PIN) is REQUIRED both times, so signing in with a passkey is itself two factors (the device
 * and the user) and skips the password and the code. Only "none" attestation is accepted: we do not check which hardware made a key.
 *
 * Right after a sign-in with the password (and the code, if the user has one) the browser's password manager may also be asked to make a
 * passkey on its own, without a dialog ("conditional create"). That one ceremony is checked without user presence and verification,
 * which the password just stood for; every other check stays. It is allowed once, for a few minutes after that sign-in only.
 */
class Passkeys
{
    private const CREATION = 'passkeys.creation';

    private const REQUEST = 'passkeys.request';

    /** The automatic one has its own options, so a dialog in the profile meanwhile does not spoil it (nor it the dialog). */
    private const CONDITIONAL_CREATION = 'passkeys.creation.conditional';

    /** The chance to make one automatically after a sign-in with the password. */
    private const OFFER = 'passkeys.offer';

    private const OFFER_MINUTES = 10;

    /** Known password managers / platforms by AAGUID (a hint for the list, never for a decision). */
    private const PROVIDERS = [
        'ea9b8d66-4d01-1d21-3ce4-b6b48cb575d4' => 'Google Password Manager',
        'adce0002-35bc-c60a-648b-0b25f1f05503' => 'Chrome on Mac',
        'fbfc3007-154e-4ecc-8c0b-6e020557d7bd' => 'Apple Passwords',
        'dd4ec289-e01d-41c9-bb89-70fa845d4bf2' => 'iCloud Keychain',
        '08987058-cadc-4b81-b6e1-30de50dcbe96' => 'Windows Hello',
        '9ddd1817-af5a-4672-a2b9-3e3dd95000a9' => 'Windows Hello',
        '6028b017-b1d4-4c02-b4b3-afcdafc96bb2' => 'Windows Hello',
        'd3452668-01fd-4c12-926c-83a4204853aa' => 'Microsoft Password Manager',
        '53414d53-554e-4700-0000-000000000000' => 'Samsung Pass',
        'bada5566-a7aa-401f-bd96-45619a55120d' => '1Password',
        'd548826e-79b4-db40-a3d8-11116f7e8349' => 'Bitwarden',
        '531126d6-e717-415c-9320-3d9aa6981239' => 'Dashlane',
        '50726f74-6f6e-5061-7373-50726f746f6e' => 'Proton Pass',
        'fdb141b2-5d84-443e-8a35-4698c205a502' => 'KeePassXC',
        '0ea242b4-43c4-4a1b-8b17-dd6d0b6baec6' => 'Keeper',
        'b84e4048-15dc-4dd0-8640-f4f60813c8af' => 'NordPass',
        'b78a0a55-6ef8-d246-a042-ba0f6d55050c' => 'LastPass',
        'f3809540-7f14-49c1-a8b3-8f813b225541' => 'Enpass',
    ];

    private ?SerializerInterface $serializer = null;

    private ?AttestationStatementSupportManager $attestation = null;

    public function __construct(private SignInJournal $journal) {}

    public static function rpId(): string
    {
        return (string) config('passkeys.rp_id');
    }

    /** The opaque id the passkey stores for its account: the user's UUID (no e-mail, no name). */
    public static function userHandle(User $user): string
    {
        return (string) $user->getKey();
    }

    /** The same as the browser and the Signal API see it. */
    public static function encodedUserHandle(User $user): string
    {
        return Base64UrlSafe::encodeUnpadded(self::userHandle($user));
    }

    public static function providerName(?string $aaguid): ?string
    {
        return $aaguid === null ? null : (self::PROVIDERS[strtolower($aaguid)] ?? null);
    }

    // --- registration ------------------------------------------------------------------------------------------------

    /**
     * The sign-in that just happened used the password (and the code, if the user has one): the password manager may now save a passkey
     * on its own. Never after a sign-in with a passkey (it is there already), a link or an admin acting as someone.
     */
    public static function offerAfterPasswordSignIn(User $user, Session $session): void
    {
        $session->put(self::OFFER, ['user' => $user->getKey(), 'expires' => now()->addMinutes(self::OFFER_MINUTES)->getTimestamp()]);
    }

    public static function offered(User $user, Session $session): bool
    {
        $offer = $session->get(self::OFFER);

        return is_array($offer) && ($offer['user'] ?? null) === $user->getKey() && ($offer['expires'] ?? 0) >= now()->getTimestamp();
    }

    /**
     * Options for the automatic passkey: the offer is used up by asking (whatever the browser does next).
     *
     * @return array<string, mixed>
     */
    public function offerOptions(User $user, Session $session): array
    {
        $offered = self::offered($user, $session);
        $session->forget(self::OFFER);

        return $offered ? $this->registrationOptions($user, $session, conditional: true) : throw PasskeyException::expired();
    }

    /** @return array<string, mixed> options for `PublicKeyCredential.parseCreationOptionsFromJSON()` */
    public function registrationOptions(User $user, Session $session, bool $conditional = false): array
    {
        $options = PublicKeyCredentialCreationOptions::create(
            rp: PublicKeyCredentialRpEntity::create((string) config('app.name'), self::rpId()),
            user: PublicKeyCredentialUserEntity::create($user->email, self::userHandle($user), $user->name),
            challenge: random_bytes(32),
            pubKeyCredParams: [PublicKeyCredentialParameters::createPk(-7), PublicKeyCredentialParameters::createPk(-257)], // ES256, RS256
            // Any authenticator (phone, computer, security key); a discoverable one, so no e-mail is needed to sign in. The automatic one
            // cannot ask for the fingerprint (there is no dialog), so it only prefers it; signing in with it later still requires it.
            authenticatorSelection: AuthenticatorSelectionCriteria::create(
                userVerification: $conditional
                    ? AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_PREFERRED
                    : AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_REQUIRED,
                residentKey: AuthenticatorSelectionCriteria::RESIDENT_KEY_REQUIREMENT_REQUIRED,
            ),
            attestation: PublicKeyCredentialCreationOptions::ATTESTATION_CONVEYANCE_PREFERENCE_NONE,
            // The same password manager does not make a second passkey for this account.
            excludeCredentials: $user->passkeys()->get()->map(fn (Passkey $p) => PublicKeyCredentialDescriptor::create(
                PublicKeyCredentialDescriptor::CREDENTIAL_TYPE_PUBLIC_KEY, Base64UrlSafe::decodeNoPadding($p->credentialId()), $p->transports(),
            ))->all(),
            timeout: (int) config('passkeys.timeout'),
        );

        $this->remember($session, $conditional ? self::CONDITIONAL_CREATION : self::CREATION, $options, $user);

        return $this->toBrowser($options);
    }

    /** Checks the browser's answer against the options of this session and keeps the new passkey. */
    public function register(User $user, string $credentialJson, ?string $name, Session $session, bool $conditional = false): Passkey
    {
        $options = $this->recall($session, $conditional ? self::CONDITIONAL_CREATION : self::CREATION, PublicKeyCredentialCreationOptions::class, $user);
        // Not sent to the browser nor kept with the options: it only tells the library to skip user presence (and verification) here.
        $options->mediation = $conditional ? PublicKeyCredentialCreationOptions::MEDIATION_CONDITIONAL : PublicKeyCredentialCreationOptions::MEDIATION_DEFAULT;
        $credential = $this->credential($credentialJson);

        if (! $credential->response instanceof AuthenticatorAttestationResponse) {
            throw PasskeyException::invalid();
        }

        try {
            $record = AuthenticatorAttestationResponseValidator::create($this->ceremonies()->creationCeremony())
                ->check($credential->response, $options, self::rpId());
        } catch (WebauthnException) {
            throw PasskeyException::invalid();
        }

        $hash = self::hash($record->publicKeyCredentialId);
        if (Passkey::where('credential_hash', $hash)->exists()) {
            throw PasskeyException::duplicate();
        }

        $aaguid = $record->aaguid->toRfc4122();
        $passkey = $user->passkeys()->forceCreate([
            'name' => mb_substr(trim((string) $name), 0, 100) ?: (self::providerName($aaguid) ?? __('passkeys.default_name')),
            'credential_hash' => $hash,
            'credential' => $this->recordToArray($record),
            'aaguid' => $aaguid === '00000000-0000-0000-0000-000000000000' ? null : $aaguid,
            'backed_up' => (bool) $record->backupStatus,
        ]);

        $this->journal->record($user, $conditional ? 'passkey_added_automatically' : 'passkey_added', ['name' => $passkey->name]);

        return $passkey;
    }

    public function remove(Passkey $passkey): void
    {
        $user = $passkey->user;
        $passkey->delete();
        $this->journal->record($user, 'passkey_removed', ['name' => $passkey->name]);
    }

    // --- signing in --------------------------------------------------------------------------------------------------

    /** @return array<string, mixed> options for `PublicKeyCredential.parseRequestOptionsFromJSON()`: any passkey of this site (discoverable). */
    public function loginOptions(Session $session): array
    {
        $options = PublicKeyCredentialRequestOptions::create(
            challenge: random_bytes(32),
            rpId: self::rpId(),
            allowCredentials: [],
            userVerification: PublicKeyCredentialRequestOptions::USER_VERIFICATION_REQUIREMENT_REQUIRED,
            timeout: (int) config('passkeys.timeout'),
        );

        $this->remember($session, self::REQUEST, $options);

        return $this->toBrowser($options);
    }

    /** Whose passkey signed the challenge of this session; the signature counter and the last use are updated. */
    public function login(string $credentialJson, Session $session): User
    {
        $options = $this->recall($session, self::REQUEST, PublicKeyCredentialRequestOptions::class);
        $credential = $this->credential($credentialJson);

        if (! $credential->response instanceof AuthenticatorAssertionResponse) {
            throw PasskeyException::invalid();
        }

        return DB::transaction(function () use ($credential, $options) {
            $passkey = Passkey::where('credential_hash', self::hash($credential->rawId))->lockForUpdate()->first();

            // A deleted account's passkeys stay until the account is purged; they open nothing.
            if ($passkey === null || $passkey->user === null) {
                throw PasskeyException::unknown();
            }

            try {
                $record = $this->serializer()->deserialize(json_encode($passkey->credential, JSON_THROW_ON_ERROR), CredentialRecord::class, 'json');
                $record = AuthenticatorAssertionResponseValidator::create($this->ceremonies()->requestCeremony())
                    ->check($record, $credential->response, $options, self::rpId(), $record->userHandle);
            } catch (WebauthnException) {
                throw PasskeyException::invalid();
            }

            $passkey->forceFill([
                'credential' => $this->recordToArray($record),
                'backed_up' => (bool) $record->backupStatus,
                'last_used_at' => now(),
            ])->save();

            return $passkey->user;
        });
    }

    // --- helpers -----------------------------------------------------------------------------------------------------

    private static function hash(string $rawCredentialId): string
    {
        return hash('sha256', $rawCredentialId);
    }

    /** The options wait in the session for their answer, bound to the user they were made for, for as long as the dialog may stay open. */
    private function remember(Session $session, string $key, object $options, ?User $user = null): void
    {
        $session->put($key, [
            'options' => $this->serializer()->serialize($options, 'json'),
            'user' => $user?->getKey(),
            'expires' => now()->addMilliseconds((int) config('passkeys.timeout'))->getTimestamp(),
        ]);
    }

    /**
     * @template T of object
     *
     * @param  class-string<T>  $class
     * @return T
     */
    private function recall(Session $session, string $key, string $class, ?User $user = null): object
    {
        $stored = $session->pull($key);

        if (! is_array($stored) || ($stored['expires'] ?? 0) < now()->getTimestamp() || ($stored['user'] ?? null) !== $user?->getKey()) {
            throw PasskeyException::expired();
        }

        return $this->serializer()->deserialize($stored['options'], $class, 'json');
    }

    private function credential(string $json): PublicKeyCredential
    {
        try {
            $credential = $this->serializer()->deserialize($json, PublicKeyCredential::class, 'json');
        } catch (Throwable) {
            throw PasskeyException::invalid();
        }

        return $credential instanceof PublicKeyCredential ? $credential : throw PasskeyException::invalid();
    }

    /** @return array<string, mixed> */
    private function toBrowser(object $options): array
    {
        return $this->serializer()->normalize($options, 'json', [AbstractObjectNormalizer::SKIP_NULL_VALUES => true]);
    }

    /** @return array<string, mixed> */
    private function recordToArray(CredentialRecord $record): array
    {
        return json_decode($this->serializer()->serialize($record, 'json'), true, flags: JSON_THROW_ON_ERROR);
    }

    private function ceremonies(): CeremonyStepManagerFactory
    {
        $factory = new CeremonyStepManagerFactory;
        $factory->setAllowedOrigins((array) config('passkeys.origins'));
        $factory->setSecuredRelyingPartyId(['localhost']); // plain http is allowed for local development only
        $factory->setAttestationStatementSupportManager($this->attestation());

        return $factory;
    }

    private function attestation(): AttestationStatementSupportManager
    {
        if ($this->attestation === null) {
            $this->attestation = AttestationStatementSupportManager::create();
            $this->attestation->add(NoneAttestationStatementSupport::create());
        }

        return $this->attestation;
    }

    /** @return SerializerInterface&NormalizerInterface */
    private function serializer(): SerializerInterface
    {
        return $this->serializer ??= (new WebauthnSerializerFactory($this->attestation()))->create();
    }
}
