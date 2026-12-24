<?php

namespace ChurchCRM\Portal\Auth;

use ChurchCRM\model\ChurchCRM\PersonDevice;
use ChurchCRM\Service\RememberedDeviceService;
use DateTimeImmutable;
use DateTimeInterface;

/**
 * What a remembered-device cookie may do (member sign-in design §6.2): the
 * device's current token signs in and is replaced; a token it replaced signs
 * in for a short grace, so parallel requests with the same cookie each get a
 * session, and after that grace it means a copy of the cookie is in use.
 * A signed-out or expired device ranks first, so it never counts as reused.
 */
enum DeviceTokenVerdict
{
    case CURRENT;
    case GRACE;
    case REUSED;
    case REVOKED;
    case EXPIRED;
    case UNKNOWN;

    public const GRACE_SECONDS = 60;

    /**
     * @param PersonDevice|null      $device     the device the token belongs to, null when none does
     * @param DateTimeInterface|null $replacedAt when the device replaced this token, null for its current token
     */
    public static function of(?PersonDevice $device, ?DateTimeInterface $replacedAt, DateTimeImmutable $now, int $lifetimeDays): self
    {
        if (!$device instanceof PersonDevice) {
            return self::UNKNOWN;
        }
        if ($device->getRevokedAt() !== null) {
            return self::REVOKED;
        }
        if (RememberedDeviceService::expiryOf($device, $lifetimeDays) <= $now) {
            return self::EXPIRED;
        }
        if ($replacedAt === null) {
            return self::CURRENT;
        }

        // Epoch seconds, so a daylight-saving change cannot stretch or cut the grace.
        return $now->getTimestamp() - $replacedAt->getTimestamp() < self::GRACE_SECONDS ? self::GRACE : self::REUSED;
    }
}
