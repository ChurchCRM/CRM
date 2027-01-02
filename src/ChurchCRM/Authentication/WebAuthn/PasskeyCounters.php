<?php

namespace ChurchCRM\Authentication\WebAuthn;

/**
 * What to store after a signature the authenticator just produced.
 *
 * A synced passkey keeps no counter and reports 0 on every use. That is
 * accepted only while the stored count is still 0. Any other drop, including
 * a fall back to 0, is a cloned authenticator and is refused. The WebAuthn
 * library has already refused a counter that did not go up.
 */
final class PasskeyCounters
{
    public static function acceptedCount(int $previous, ?int $reported): ?int
    {
        $reported ??= 0;
        if ($reported === 0) {
            return $previous === 0 ? 0 : null;
        }
        if ($reported <= $previous) {
            return null;
        }

        return $reported;
    }
}
