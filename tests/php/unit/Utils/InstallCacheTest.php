<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\InstallCache;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

$documentRoot = sys_get_temp_dir() . '/install-cache-' . bin2hex(random_bytes(4));
mkdir($documentRoot);
SystemURLs::init('', [], $documentRoot);
$file = $documentRoot . '/Include/cache/sample.php';

try {
    Assert::null(InstallCache::get('sample'));

    InstallCache::put('sample', ['a@example.test'], 60, 'key-one');
    Assert::same(['a@example.test'], InstallCache::get('sample', 'key-one'));
    Assert::null(InstallCache::get('sample', 'key-two'));
    Assert::true(str_starts_with(file_get_contents($file), '<?php __halt_compiler();'));
    Assert::notContains('key-one', file_get_contents($file));

    InstallCache::put('sample', [], 60);
    Assert::same([], InstallCache::get('sample'));

    InstallCache::put('sample', ['old'], -1);
    Assert::null(InstallCache::get('sample'));

    InstallCache::put('sample', ['new'], 60);
    InstallCache::forget('sample');
    Assert::null(InstallCache::get('sample'));
} finally {
    @unlink($file);
    @rmdir($documentRoot . '/Include/cache');
    @rmdir($documentRoot . '/Include');
    rmdir($documentRoot);
}
