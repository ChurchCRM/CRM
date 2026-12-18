<?php

declare(strict_types=1);

use ChurchCRM\Backup\BackupJob;
use ChurchCRM\Backup\BackupType;
use ChurchCRM\Backup\RestoreJob;
use ChurchCRM\dto\SystemURLs;
use Tester\Assert;

require_once dirname(__DIR__, 2) . '/bootstrap.php';

$dir = sys_get_temp_dir() . '/crm-backup-images-' . bin2hex(random_bytes(6));
$documentRoot = "$dir/app";
$images = "$documentRoot/Images";
$persistent = "$dir/persistent";
mkdir($images, 0700, true);
foreach (['Person', 'Family'] as $kind) {
    mkdir("$persistent/$kind", 0700, true);
    file_put_contents("$persistent/$kind/.htaccess", 'Require all denied');
    symlink("$persistent/$kind", "$images/$kind");
}
mkdir("$images/TaxSignatures");
file_put_contents("$persistent/Person/1.png", 'person');
file_put_contents("$persistent/Family/2.jpg", 'family');
file_put_contents("$persistent/church-logo.png", 'logo');
$guid = '0a1b2c3d-0000-4000-8000-0123456789ab';
file_put_contents("$persistent/Person/$guid.png", 'person');
file_put_contents("$persistent/Person/$guid.png." . getmypid() . '.tmp', 'half-written heal copy');
file_put_contents("$images/church-letterhead.png", 'letterhead');
file_put_contents("$images/TaxSignatures/signature.png", 'signature');
file_put_contents("$images/shipped.png", 'shipped');
symlink("$persistent/church-logo.png", "$images/church-logo.png");
SystemURLs::init('/', [], $documentRoot);

$job = new BackupJob('test', (string) BackupType::FULL_BACKUP);
$phar = new PharData("$dir/test.tar");

try {
    (new ReflectionMethod(BackupJob::class, 'addImages'))->invoke($job, $phar);

    $archive = "phar://$dir/test.tar";
    Assert::same(['Images'], array_values(array_diff(scandir("$archive/"), ['.', '..'])));
    Assert::same('person', file_get_contents("$archive/Images/Person/1.png"));
    Assert::same('family', file_get_contents("$archive/Images/Family/2.jpg"));
    // The legacy file and its healed GUID copy are both archived; the in-flight heal copy is not.
    Assert::same('person', file_get_contents("$archive/Images/Person/$guid.png"));
    Assert::false(file_exists("$archive/Images/Person/$guid.png." . getmypid() . '.tmp'));
    Assert::same('logo', file_get_contents("$archive/Images/church-logo.png"));
    Assert::same('letterhead', file_get_contents("$archive/Images/church-letterhead.png"));
    Assert::same('signature', file_get_contents("$archive/Images/TaxSignatures/signature.png"));
    Assert::same('shipped', file_get_contents("$archive/Images/shipped.png"));

    $phar->extractTo("$dir/extracted");
    unlink("$persistent/Person/1.png");
    file_put_contents("$persistent/Person/3.png", 'added after the backup');
    file_put_contents("$persistent/church-logo.png", 'newer logo');
    unlink("$images/church-letterhead.png");

    $restore = (new ReflectionClass(RestoreJob::class))->newInstanceWithoutConstructor();
    (new ReflectionMethod(RestoreJob::class, 'replaceImages'))->invoke($restore, "$dir/extracted/Images", $images);

    foreach (['Person', 'Family', 'church-logo.png'] as $link) {
        Assert::true(is_link("$images/$link"), "$link is still a link");
    }
    Assert::same('person', file_get_contents("$persistent/Person/1.png"));
    Assert::false(file_exists("$persistent/Person/3.png"));
    Assert::same('Require all denied', file_get_contents("$persistent/Person/.htaccess"));
    Assert::same('family', file_get_contents("$persistent/Family/2.jpg"));
    Assert::same('logo', file_get_contents("$persistent/church-logo.png"));
    Assert::same('letterhead', file_get_contents("$images/church-letterhead.png"));
    Assert::same('signature', file_get_contents("$images/TaxSignatures/signature.png"));
} finally {
    unset($phar);
    exec('rm -rf ' . escapeshellarg($dir) . ' ' . escapeshellarg($_SESSION['backup_job_temp_dir']));
}
