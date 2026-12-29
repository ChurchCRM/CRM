<?php

namespace ChurchCRM\Portal\Auth;

use DateTimeImmutable;

/**
 * A remembered device's token for the cookie, never stored. The value is null
 * after a sign-in with the token the device just replaced: the browser already
 * holds the current one.
 */
final readonly class RememberedDeviceToken
{
    public function __construct(
        public int $deviceId,
        public ?string $value,
        public DateTimeImmutable $expiresAt,
    ) {
    }
}
