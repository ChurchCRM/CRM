<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\InstallCache;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

$documentRoot = sys_get_temp_dir() . '/install-cache-' . bin2hex(random_bytes(4));
mkdir($documentRoot);
SystemURLs::init('', [], $documentRoot);
$fallbackDir = sys_get_temp_dir() . '/churchcrm-cache-' . substr(hash('sha256', $documentRoot), 0, 12);
$fallback = $fallbackDir . '/sample.php';

try {
    // A file where Include/ should be makes the primary write fail.
    file_put_contents($documentRoot . '/Include', '');
    InstallCache::put('sample', ['old'], 60);
    Assert::same(['old'], InstallCache::get('sample'));

    // A successful primary write retires the fallback, so expiry cannot revive it.
    unlink($documentRoot . '/Include');
    InstallCache::put('sample', ['new'], -1);
    Assert::false(file_exists($fallback));
    Assert::null(InstallCache::get('sample'));
} finally {
    @unlink($fallback);
    @rmdir($fallbackDir);
    @unlink($documentRoot . '/Include/cache/sample.php');
    @rmdir($documentRoot . '/Include/cache');
    @rmdir($documentRoot . '/Include');
    @unlink($documentRoot . '/Include');
    rmdir($documentRoot);
}
