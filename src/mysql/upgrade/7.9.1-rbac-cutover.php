<?php

use ChurchCRM\model\ChurchCRM\Map\UserTableMap;
use ChurchCRM\Service\RoleCutover;
use Propel\Runtime\Propel;

// A refusal or a rolled-back check must be retryable. UpgradeService leaves a
// script at "started" and will not run it again, so clear that row before the
// error leaves this file. DDL inside RoleCutover commits on its own; this
// delete runs only when convert() throws, which is before those drops.

$cutoverConnection = Propel::getWriteConnection(UserTableMap::DATABASE_NAME);
$session = isset($_SESSION) ? ($_SESSION[RoleCutover::SESSION_ID] ?? null) : null;
$backup = isset($_SESSION) ? ($_SESSION[RoleCutover::SESSION_BACKUP] ?? null) : null;
$owner = isset($_SESSION[RoleCutover::SESSION_OWNER]) && $_SESSION[RoleCutover::SESSION_OWNER] !== ''
    ? (int) $_SESSION[RoleCutover::SESSION_OWNER]
    : null;

try {
    (new RoleCutover())->convert(
        $cutoverConnection,
        is_string($session) ? $session : null,
        is_string($backup) ? $backup : null,
        $owner,
    );
} catch (Throwable $e) {
    try {
        $clear = $cutoverConnection->prepare(
            'DELETE FROM database_upgrade_progress WHERE target_version = ? AND script_path = ? AND status = ?',
        );
        $clear->execute([RoleCutover::TARGET_VERSION, RoleCutover::SCRIPT_PATH, 'started']);
    } catch (Throwable) {
    }

    throw $e;
}
