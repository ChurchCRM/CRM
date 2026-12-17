<?php

declare(strict_types=1);

use ChurchCRM\Service\CutoverWizard;
use ChurchCRM\Service\RoleCutover;
use ChurchCRM\Service\UpgradeService;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

Assert::true(UpgradeService::isHeldScript(RoleCutover::SCRIPT_PATH));
Assert::false(UpgradeService::isHeldScript(RoleCutover::SCRIPT_PATH, true));
Assert::false(UpgradeService::isHeldScript('/mysql/upgrade/7.9.0-places.sql'));

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start(['use_cookies' => false, 'cache_limiter' => '']);
}
$_SESSION = [];
$wizard = new CutoverWizard();
Assert::false($wizard->sameSessionBackup());
$wizard->rememberBackup();
Assert::true($wizard->sameSessionBackup());
Assert::same($_SESSION[RoleCutover::SESSION_ID], $_SESSION[RoleCutover::SESSION_BACKUP]);
$_SESSION[RoleCutover::SESSION_BACKUP] = 'other-session';
Assert::false($wizard->sameSessionBackup());
