<?php

namespace ChurchCRM\Authentication\WebAuthn;

/**
 * One ceremony's challenge, kept in the PHP session, used once, and expired.
 * A sign-in page may ask for options more than once (the autofill request,
 * then the button), so each sign-in challenge waits under its own value
 * until the answer names it.
 */
final class PasskeyChallengeStore
{
    private const ADD = 'add';
    private const SIGN_IN = 'sign-in';
    private const SIGN_IN_KEPT = 5;
    private const MAX_CLIENT_DATA_BYTES = 8192;

    public function __construct(
        private readonly string $sessionKey,
        private readonly int $addSeconds = 300,
        private readonly int $signInSeconds = 600,
    ) {
    }

    public function rememberAdd(int $ownerId, string $challenge, string $userHandle, int $sessionVersion = 0): void
    {
        $_SESSION[$this->sessionKey][self::ADD] = [
            'challenge' => PasskeyCodec::toBase64Url($challenge),
            'ownerId' => $ownerId,
            'userHandle' => PasskeyCodec::toBase64Url($userHandle),
            'sessionVersion' => $sessionVersion,
            'expiresAt' => time() + $this->addSeconds,
        ];
    }

    /**
     * @return array{challenge: string, userHandle: string|null, sessionVersion: int}|null
     */
    public function takeAdd(int $ownerId): ?array
    {
        $stored = $_SESSION[$this->sessionKey][self::ADD] ?? null;
        unset($_SESSION[$this->sessionKey][self::ADD]);
        if (!is_array($stored) || (int) ($stored['expiresAt'] ?? 0) < time() || ($stored['ownerId'] ?? null) !== $ownerId) {
            return null;
        }
        $challenge = PasskeyCodec::fromBase64Url((string) ($stored['challenge'] ?? ''));
        if ($challenge === null) {
            return null;
        }

        return [
            'challenge' => $challenge,
            'userHandle' => is_string($stored['userHandle'] ?? null) ? PasskeyCodec::fromBase64Url($stored['userHandle']) : null,
            'sessionVersion' => (int) ($stored['sessionVersion'] ?? 0),
        ];
    }

    public function rememberSignIn(string $challenge): void
    {
        $live = array_filter(
            (array) ($_SESSION[$this->sessionKey][self::SIGN_IN] ?? []),
            static fn (mixed $expiresAt): bool => is_int($expiresAt) && $expiresAt >= time()
        );
        $live[PasskeyCodec::toBase64Url($challenge)] = time() + $this->signInSeconds;
        $_SESSION[$this->sessionKey][self::SIGN_IN] = array_slice($live, -self::SIGN_IN_KEPT, null, true);
    }

    public function takeSignIn(string $clientDataJson): ?string
    {
        if (strlen($clientDataJson) > self::MAX_CLIENT_DATA_BYTES) {
            return null;
        }
        $clientData = json_decode($clientDataJson, true);
        $named = is_array($clientData) && is_string($clientData['challenge'] ?? null) ? $clientData['challenge'] : '';
        $expiresAt = $_SESSION[$this->sessionKey][self::SIGN_IN][$named] ?? null;
        if ($named === '' || $expiresAt === null) {
            return null;
        }
        unset($_SESSION[$this->sessionKey][self::SIGN_IN][$named]);

        return is_int($expiresAt) && $expiresAt >= time() ? PasskeyCodec::fromBase64Url($named) : null;
    }
}
