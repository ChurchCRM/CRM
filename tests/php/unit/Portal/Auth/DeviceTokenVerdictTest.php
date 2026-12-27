<?php

declare(strict_types=1);

use ChurchCRM\model\ChurchCRM\PersonDevice;
use ChurchCRM\Portal\Auth\DeviceTokenVerdict;
use Tester\Assert;

require dirname(__DIR__, 3) . '/bootstrap.php';

$now = new DateTimeImmutable('2026-11-01 06:30:00', new DateTimeZone('UTC'));

$device = static function (string $created = '2026-10-25 12:00:00', string $expires = '2026-11-24 12:00:00', ?string $revoked = null): PersonDevice {
    return (new PersonDevice())
        ->setCreatedAt($created)
        ->setExpiresAt($expires)
        ->setRevokedAt($revoked);
};
$secondsAgo = static fn (int $seconds): DateTimeImmutable => $now->modify(sprintf('-%d seconds', $seconds));

Assert::same(DeviceTokenVerdict::UNKNOWN, DeviceTokenVerdict::of(null, null, $now, 30), 'a hash no device holds');
Assert::same(DeviceTokenVerdict::CURRENT, DeviceTokenVerdict::of($device(), null, $now, 30), "the device's current token");

Assert::same(DeviceTokenVerdict::GRACE, DeviceTokenVerdict::of($device(), $secondsAgo(59), $now, 30), 'replaced 59 seconds ago');
Assert::same(DeviceTokenVerdict::REUSED, DeviceTokenVerdict::of($device(), $secondsAgo(60), $now, 30), 'replaced 60 seconds ago');
Assert::same(DeviceTokenVerdict::REUSED, DeviceTokenVerdict::of($device(), $secondsAgo(61), $now, 30), 'replaced 61 seconds ago');

$revoked = $device(revoked: '2026-10-31 12:00:00');
Assert::same(DeviceTokenVerdict::REVOKED, DeviceTokenVerdict::of($revoked, $secondsAgo(3600), $now, 30), 'a signed-out device is never reused');
Assert::same(DeviceTokenVerdict::REVOKED, DeviceTokenVerdict::of($revoked, null, $now, 30), 'the current token of a signed-out device');

$expired = $device(expires: '2026-10-31 12:00:00');
Assert::same(DeviceTokenVerdict::EXPIRED, DeviceTokenVerdict::of($expired, $secondsAgo(3600), $now, 30), 'an expired device is never reused');
Assert::same(DeviceTokenVerdict::EXPIRED, DeviceTokenVerdict::of($device(), $secondsAgo(3600), $now, 3), 'a lifetime lowered below the device age ends it');

// 01:59:30 EDT and 01:00:10 EST are 40 seconds apart, though the wall clock went back.
$newYork = new DateTimeZone('America/New_York');
$beforeFallBack = new DateTimeImmutable('2026-11-01 05:59:30', new DateTimeZone('UTC'));
$afterFallBack = (new DateTimeImmutable('2026-11-01 06:00:10', new DateTimeZone('UTC')))->setTimezone($newYork);
Assert::same('01:00:10', $afterFallBack->format('H:i:s'));
Assert::same(DeviceTokenVerdict::GRACE, DeviceTokenVerdict::of($device(), $beforeFallBack, $afterFallBack, 30), 'the grace counts real seconds across the clock change');
$hourLater = $afterFallBack->modify('+59 minutes');
Assert::same(DeviceTokenVerdict::REUSED, DeviceTokenVerdict::of($device(), $beforeFallBack, $hourLater, 30), 'the repeated hour does not stretch the grace');
