<?php

declare(strict_types=1);

use ChurchCRM\Utils\SystemIdentity;
use Tester\Assert;

require __DIR__ . '/../../bootstrap.php';

$tmpDir = sys_get_temp_dir() . '/churchcrm-system-id-' . bin2hex(random_bytes(4));
mkdir($tmpDir, 0777, true);
$idFile = $tmpDir . '/SystemID.php';

$path = new ReflectionProperty(SystemIdentity::class, 'path');
$previousPath = $path->getValue();

try {
    $path->setValue(null, $idFile);

    // Clean install: ensure() mints a new ID when none exists.
    $cleanId = SystemIdentity::ensure('11111111-1111-4111-8111-111111111111');
    Assert::same('11111111-1111-4111-8111-111111111111', $cleanId);
    Assert::same('11111111-1111-4111-8111-111111111111', SystemIdentity::read());

    // Reconnecting an existing database: adopt() replaces the provisional ID.
    SystemIdentity::adopt('22222222-2222-4222-8222-222222222222');
    Assert::same('22222222-2222-4222-8222-222222222222', SystemIdentity::read());

    // Setup route adopts the retained database ID before creating Include/Config.php.
    $setupSource = file_get_contents(dirname(__DIR__, 4) . '/src/setup/routes/setup.php');
    Assert::type('string', $setupSource);
    $adoptPos = strpos($setupSource, "SystemIdentity::adopt(\$connection['systemId'])");
    $configWritePos = strpos($setupSource, "fopen(\$configFile, 'x')");
    Assert::notSame(false, $adoptPos);
    Assert::notSame(false, $configWritePos);
    Assert::true($adoptPos < $configWritePos);
} finally {
    $path->setValue(null, $previousPath);
    @unlink($idFile);
    @rmdir($tmpDir);
}
