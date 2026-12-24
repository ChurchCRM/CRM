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

// Backup base name sanitizes slashes and non-filename characters from configured date formats (e.g. m/d/Y)
Assert::same('GraceChurch-12-24-2026', CutoverWizard::sanitizeBackupBaseName('Grace Church!', '12/24/2026'));
Assert::same('ChurchCRM-20261224-080500', CutoverWizard::sanitizeBackupBaseName('', '20261224-080500'));
Assert::false(str_contains(CutoverWizard::sanitizeBackupBaseName('First/Church', '2026/12/24 08:05'), '/'));

// Failed backup retry preserves an existing previous archive on disk
$tmpDir = sys_get_temp_dir() . '/churchcrm_cutover_test_' . bin2hex(random_bytes(4));
mkdir($tmpDir, 0700, true);
$archiveName = 'ChurchCRM-20261224.sql.gz';
file_put_contents($tmpDir . '/' . $archiveName, 'fake-archive');
try {
    $_SESSION = [];
    $wizard->rememberBackup();
    $_SESSION[CutoverWizard::FILE_KEY] = $archiveName;
    $_SESSION['backup_job_temp_dir'] = '/tmp/failed-new-dir';
    $_SESSION['backup_job_files'] = [];

    $wizard->restoreOrClearPreviousBackup($tmpDir, [$archiveName]);
    Assert::true($wizard->sameSessionBackup());
    Assert::same($tmpDir, $_SESSION['backup_job_temp_dir']);
    Assert::same([$archiveName], $_SESSION['backup_job_files']);
    Assert::same($archiveName, $_SESSION[CutoverWizard::FILE_KEY]);

    // When the previous archive is gone, ready state is cleared so the wizard offers Create Backup again
    unlink($tmpDir . '/' . $archiveName);
    $wizard->restoreOrClearPreviousBackup($tmpDir, [$archiveName]);
    Assert::false($wizard->sameSessionBackup());
    Assert::false(isset($_SESSION[CutoverWizard::FILE_KEY]));
} finally {
    @unlink($tmpDir . '/' . $archiveName);
    @rmdir($tmpDir);
}
