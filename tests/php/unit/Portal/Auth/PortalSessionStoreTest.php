<?php

declare(strict_types=1);

use ChurchCRM\Portal\Auth\PortalPrincipal;
use ChurchCRM\Portal\Auth\PortalSessionStore;
use ChurchCRM\Portal\Auth\SignInMethod;
use Tester\Assert;

require dirname(__DIR__, 3) . '/bootstrap.php';

ini_set('error_log', sys_get_temp_dir() . '/churchcrm-test-portal-session-rotation.log');

Assert::exception(static fn () => PortalSessionStore::regenerateId(), RuntimeException::class);

session_save_path(sys_get_temp_dir());
ini_set('session.use_cookies', '0');
ob_start();
session_start();
$before = session_id();
PortalSessionStore::regenerateId();
$after = session_id();
ob_end_flush();
Assert::notSame($before, $after, 'an active session before output is rotated');

echo "\n";
Assert::exception(static fn () => PortalSessionStore::regenerateId(), RuntimeException::class);
Assert::same($after, session_id(), 'headers already sent keeps the id');
session_destroy();

// A session started from a remembered device stays tied to it, so signing the
// device out ends the session. Only a new sign-in (save) or an end (clear) unties it.
$_SESSION = [];
$principal = new PortalPrincipal(57, SignInMethod::DEVICE, new DateTimeImmutable(), 0);
PortalSessionStore::save($principal);
PortalSessionStore::setDeviceId(12);
PortalSessionStore::touch();
Assert::same(12, PortalSessionStore::deviceId(), 'activity keeps the device tie');
Assert::same(57, PortalSessionStore::load()?->personId);

PortalSessionStore::save($principal);
Assert::null(PortalSessionStore::deviceId(), 'a new sign-in drops the tie');

PortalSessionStore::setDeviceId(12);
PortalSessionStore::clear();
Assert::null(PortalSessionStore::deviceId(), 'ending the session drops the tie');
