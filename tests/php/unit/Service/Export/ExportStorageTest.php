<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\Export\ExportStorage;
use Tester\Assert;

require dirname(__DIR__, 3) . '/bootstrap.php';

$tmpRoot = realpath(sys_get_temp_dir()) . '/churchcrm-export-storage-test-' . bin2hex(random_bytes(8));
mkdir($tmpRoot, 0700);
$docRoot = $tmpRoot . '/html';
$sharedRoot = $tmpRoot . '/shared-data';
mkdir($docRoot, 0755);
mkdir($sharedRoot, 0755);

$cleanup = static function (string $dir): void {
    if (!is_dir($dir)) {
        return;
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
        $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($dir);
};

try {
    SystemURLs::init('', [], $docRoot);

    // Web and scheduler containers share /var/lib/churchcrm; both must read/write the same exports dir.
    $writer = new ExportStorage($sharedRoot);
    $reader = new ExportStorage($sharedRoot);
    $name = $writer->write('hello export');

    $exportsDir = $sharedRoot . DIRECTORY_SEPARATOR . 'exports-' . substr(hash('sha256', $docRoot), 0, 16);
    $filePath = $exportsDir . DIRECTORY_SEPARATOR . $name;
    Assert::true(is_dir($exportsDir));
    Assert::true(is_file($filePath));
    if (DIRECTORY_SEPARATOR === '/') {
        Assert::same(0700, fileperms($exportsDir) & 0777);
        Assert::same(0600, fileperms($filePath) & 0777);
    }
    Assert::same('hello export', $reader->read($name));

    // Orphan cleanup removes old unreferenced files and keeps referenced ones.
    $stale = $writer->write('old orphan');
    $stalePath = $exportsDir . DIRECTORY_SEPARATOR . $stale;
    touch($stalePath, time() - 7200);
    $reader->deleteUnreferenced([$name]);
    Assert::false(file_exists($stalePath));
    Assert::true(file_exists($filePath));

    // Another install with the same data root keeps its own folder, so its cleanup leaves this file alone.
    $otherRoot = $tmpRoot . '/other-site';
    mkdir($otherRoot, 0755);
    SystemURLs::init('', [], $otherRoot);
    $other = new ExportStorage($sharedRoot);
    $other->delete($other->write('other site'));
    touch($filePath, time() - 7200);
    $other->deleteUnreferenced([]);
    SystemURLs::init('', [], $docRoot);
    Assert::true(file_exists($filePath));

    $reader->delete($name);
    Assert::false(file_exists($filePath));

    // A shared root inside the document root is ignored so exports stay outside the web root.
    $insideDocRoot = $docRoot . '/inside';
    mkdir($insideDocRoot, 0755);
    $fallback = new ExportStorage($insideDocRoot);
    $fallbackName = $fallback->write('outside web root');
    Assert::same([], glob($insideDocRoot . '/exports*'));
    Assert::same('outside web root', $fallback->read($fallbackName));
    $fallback->delete($fallbackName);

    // A subdirectory install publishes the folder above it, so files go beside that folder instead.
    $site = $tmpRoot . '/hosting/public_html';
    foreach (['/crm', '/apps/crm'] as $urlPath) {
        mkdir($site . $urlPath, 0755, true);
        SystemURLs::init($urlPath, [], $site . $urlPath);
        $nested = new ExportStorage('');
        $nestedName = $nested->write('subdirectory');
        $folder = $tmpRoot . '/hosting/churchcrm-exports-' . substr(hash('sha256', $site . $urlPath), 0, 16);
        Assert::true(is_file($folder . '/' . $nestedName));
        Assert::same("Require all denied\n", file_get_contents($folder . '/.htaccess'));
        Assert::true(is_file($folder . '/index.html'));
        Assert::same('subdirectory', $nested->read($nestedName));
    }
    Assert::same(['apps', 'crm'], array_values(array_diff(scandir($site), ['.', '..'])));
    Assert::same(['crm'], array_values(array_diff(scandir($site . '/apps'), ['.', '..'])));

    // A URL path that does not match the folder, such as an alias, leaves the web root unknown.
    SystemURLs::init('/alias', [], $site . '/crm');
    $aliased = new ExportStorage('');
    $aliasedName = $aliased->write('alias');
    Assert::same('alias', $aliased->read($aliasedName));
    $aliased->delete($aliasedName);
    Assert::same(['apps', 'crm'], array_values(array_diff(scandir($site), ['.', '..'])));
} finally {
    $cleanup($tmpRoot);
}
