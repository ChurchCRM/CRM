<?php

namespace ChurchCRM\Authentication\WebAuthn;

use ChurchCRM\dto\ChurchMetaData;
use lbuchs\WebAuthn\WebAuthn;
use RuntimeException;
use stdClass;

/**
 * The lbuchs/webauthn calls member and staff passkeys share: ceremony
 * options, attestation, and the assertion check. Each caller keeps its own
 * credential table and its own challenge store.
 */
final class WebAuthnClient
{
    public const CEREMONY_SECONDS = 300;
    public const MAX_CLIENT_DATA_BYTES = 8192;
    public const MAX_AUTHENTICATOR_BYTES = 65536;

    private const TRANSPORTS = ['ble', 'hybrid', 'internal', 'nfc', 'smart-card', 'usb'];

    /**
     * @param list<string> $excludeCredentialIds raw credential ids already on the account
     *
     * @return array{publicKey: array<string, mixed>, challenge: string}
     */
    public static function creationOptions(string $userHandle, string $userName, string $displayName, array $excludeCredentialIds): array
    {
        $webAuthn = self::client();
        $args = $webAuthn->getCreateArgs(
            $userHandle,
            $userName,
            $displayName,
            self::CEREMONY_SECONDS,
            'required',
            'required',
            null,
            $excludeCredentialIds
        );
        // Attestation is not checked against any root, so none is asked for.
        $args->publicKey->attestation = 'none';
        $args->publicKey->extensions = new stdClass();

        return [
            'publicKey' => self::toArray($args->publicKey),
            'challenge' => $webAuthn->getChallenge()->getBinaryString(),
        ];
    }

    /**
     * @return array{publicKey: array<string, mixed>, challenge: string}
     */
    public static function requestOptions(): array
    {
        $webAuthn = self::client();
        $args = $webAuthn->getGetArgs([], self::CEREMONY_SECONDS, true, true, true, true, true, 'required');

        return [
            'publicKey' => self::toArray($args->publicKey),
            'challenge' => $webAuthn->getChallenge()->getBinaryString(),
        ];
    }

    public static function processCreate(string $clientDataJson, string $attestationObject, string $challenge, bool $strictPort = true): object
    {
        if (!self::isOwnClientData($clientDataJson, 'webauthn.create', $strictPort) || strlen($attestationObject) > self::MAX_AUTHENTICATOR_BYTES) {
            throw new RuntimeException('client data or attestation not accepted');
        }

        return self::client()->processCreate($clientDataJson, $attestationObject, $challenge, true, true, false, false);
    }

    /**
     * The sign count to store after a valid, user-verified assertion.
     * Null is never returned: a refused assertion throws.
     */
    public static function verifiedSignCount(
        string $clientDataJson,
        string $authenticatorData,
        string $signature,
        string $publicKey,
        string $challenge,
        int $previousCount,
        bool $strictPort = true,
    ): int {
        if (!self::isOwnClientData($clientDataJson, 'webauthn.get', $strictPort) || strlen($authenticatorData) > self::MAX_AUTHENTICATOR_BYTES) {
            throw new RuntimeException('client data or authenticator data not accepted');
        }

        $webAuthn = self::client();
        $webAuthn->processGet($clientDataJson, $authenticatorData, $signature, $publicKey, $challenge, $previousCount, true, true);
        $next = PasskeyCounters::acceptedCount($previousCount, $webAuthn->getSignatureCounter());
        if ($next === null) {
            throw new RuntimeException('sign count did not advance');
        }

        return $next;
    }

    public static function userHandleMatches(string $storedBase64Url, string $presented): bool
    {
        if ($presented === '') {
            return true;
        }

        return hash_equals($storedBase64Url, PasskeyCodec::toBase64Url($presented));
    }

    /**
     * @param list<string> $transports
     *
     * @return list<string>
     */
    public static function knownTransports(array $transports): array
    {
        return array_values(array_intersect(self::TRANSPORTS, $transports));
    }

    /**
     * The origin is this site's host exactly (not merely ending in it), and
     * the request is neither cross-origin nor token-bound.
     */
    public static function isOwnClientData(string $clientDataJson, string $type, bool $strictPort = true): bool
    {
        if (strlen($clientDataJson) > self::MAX_CLIENT_DATA_BYTES) {
            return false;
        }
        $clientData = json_decode($clientDataJson, true);
        if (!is_array($clientData) || ($clientData['type'] ?? null) !== $type || ($clientData['crossOrigin'] ?? false) === true) {
            return false;
        }
        if (($clientData['tokenBinding']['status'] ?? null) === 'present') {
            return false;
        }

        return is_string($clientData['origin'] ?? null) && PasskeyRelyingParty::acceptsOrigin($clientData['origin'], $strictPort);
    }

    private static function client(): WebAuthn
    {
        $name = trim((string) ChurchMetaData::getChurchName());

        return new WebAuthn($name !== '' ? $name : 'ChurchCRM', PasskeyRelyingParty::rpId(), null, true);
    }

    /**
     * @return array<string, mixed>
     */
    private static function toArray(stdClass $options): array
    {
        return json_decode(json_encode($options, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
    }
}
