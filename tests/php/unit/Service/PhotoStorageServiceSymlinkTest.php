<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\PhotoStorageService;
use ChurchCRM\Utils\FileSystemUtils;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

$baseDir = sys_get_temp_dir() . '/churchcrm-symlink-test-' . uniqid('', true);
$targetDir = $baseDir . '/target-outside';
$parentDir = $baseDir . '/parent';
$nestedSymlink = $parentDir . '/nested-link';
$targetFile = $targetDir . '/keep-me.txt';

@mkdir($targetDir, 0777, true);
@mkdir($parentDir, 0777, true);
file_put_contents($targetFile, 'important');
symlink($targetDir, $nestedSymlink);

FileSystemUtils::recursiveRemoveDirectory($parentDir);

Assert::false(is_dir($parentDir), 'parent directory should be removed');
Assert::false(is_link($nestedSymlink), 'nested symlink should be unlinked');
Assert::true(file_exists($targetFile), 'target files outside symlinked folder must not be deleted');

@unlink($targetFile);
@rmdir($targetDir);
@rmdir($baseDir);

// Temporarily unavailable persistent storage symlink for canonical Person/Family folders
// must be preserved and reported rather than replaced with local storage.
$docRoot = sys_get_temp_dir() . '/churchcrm-doc-root-' . uniqid('', true);
$imagesRoot = $docRoot . '/Images';
@mkdir($imagesRoot, 0777, true);
$personLink = $imagesRoot . '/Person';
$legacyLink = $imagesRoot . '/person';
$missingTarget = $docRoot . '/unavailable-mount/Person';
symlink($missingTarget, $personLink);
symlink($missingTarget, $legacyLink);

$docRootProp = new ReflectionProperty(SystemURLs::class, 'documentRoot');
$prevDocRoot = $docRootProp->getValue();
$docRootProp->setValue(null, $docRoot);

try {
    Assert::exception(
        static fn () => PhotoStorageService::deleteAll(),
        \RuntimeException::class
    );
    Assert::true(is_link($personLink), 'canonical Person symlink binding must be preserved when target is unavailable');

    // Legacy lowercase dangling symlink is unlinked when canonical folders are valid directories.
    @unlink($personLink);
    @mkdir($personLink, 0777, true);
    @mkdir($imagesRoot . '/Family', 0777, true);
    PhotoStorageService::deleteAll();
    Assert::false(is_link($legacyLink), 'legacy lowercase dangling symlink should be unlinked');
} finally {
    $docRootProp->setValue(null, $prevDocRoot);
    @unlink($legacyLink);
    @unlink($personLink);
    @rmdir($personLink);
    @rmdir($imagesRoot . '/Family');
    @rmdir($imagesRoot);
    @rmdir($docRoot);
}
