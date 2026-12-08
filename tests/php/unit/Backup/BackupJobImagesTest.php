<?php

declare(strict_types=1);

use ChurchCRM\Backup\BackupJob;
use ChurchCRM\Backup\BackupType;
use ChurchCRM\dto\SystemURLs;
use Tester\Assert;

require_once dirname(__DIR__, 2) . '/bootstrap.php';

$dir = sys_get_temp_dir() . '/crm-backup-images-' . bin2hex(random_bytes(6));
$documentRoot = "$dir/app";
$persistent = "$dir/persistent";
mkdir("$documentRoot/Images", 0700, true);
mkdir("$persistent/Person", 0700, true);
file_put_contents("$persistent/church-logo.png", 'logo');
file_put_contents("$documentRoot/Images/shipped.png", 'shipped');
symlink("$persistent/church-logo.png", "$documentRoot/Images/church-logo.png");
symlink("$persistent/Person", "$documentRoot/Images/Person");
SystemURLs::init('/', [], $documentRoot);

$job = new BackupJob('test', (string) BackupType::FULL_BACKUP);
$phar = new PharData("$dir/test.tar");

try {
    (new ReflectionMethod(BackupJob::class, 'addImages'))->invoke($job, $phar);

    $archive = "phar://$dir/test.tar";
    Assert::same(['Images'], array_map(fn ($entry) => $entry->getFilename(), iterator_to_array($phar, false)));
    Assert::same('logo', file_get_contents("$archive/Images/church-logo.png"));
    Assert::same('shipped', file_get_contents("$archive/Images/shipped.png"));
    Assert::true(is_dir("$archive/Images/Person"));
} finally {
    unset($phar);
    exec('rm -rf ' . escapeshellarg($dir) . ' ' . escapeshellarg($_SESSION['backup_job_temp_dir']));
}
