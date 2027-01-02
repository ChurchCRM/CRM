<?php

namespace ChurchCRM\Authentication\WebAuthn;

/**
 * Base64url for WebAuthn fields, without padding. Shared by member and staff passkeys.
 */
final class PasskeyCodec
{
    public static function toBase64Url(string $binary): string
    {
        return rtrim(strtr(base64_encode($binary), '+/', '-_'), '=');
    }

    public static function fromBase64Url(string $text): ?string
    {
        if ($text === '' || preg_match('/^[A-Za-z0-9_-]+$/', $text) !== 1) {
            return null;
        }
        $binary = base64_decode(strtr($text, '-_', '+/'), true);

        return $binary === false ? null : $binary;
    }
}
