<?php

declare(strict_types=1);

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
