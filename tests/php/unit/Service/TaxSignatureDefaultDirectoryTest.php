<?php

declare(strict_types=1);

namespace ChurchCRM\Service;

use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

$dir = sys_get_temp_dir() . '/crm-tax-signature-' . bin2hex(random_bytes(6));
$dataDisk = "$dir/data/TaxSignatures";
$elsewhere = "$dir/elsewhere";
mkdir($dataDisk, 0700, true);
mkdir($elsewhere, 0700, true);
mkdir("$dir/plain", 0700, true);
symlink($dataDisk, "$dir/linked");
symlink($elsewhere, "$dir/other");

$default = new \ReflectionMethod(TaxSignatureService::class, 'defaultDirectory');

try {
    Assert::same($dataDisk, $default->invoke(null, "$dir/linked", $dataDisk));
    Assert::same("$dir/plain", $default->invoke(null, "$dir/plain", $dataDisk));
    Assert::same("$dir/other", $default->invoke(null, "$dir/other", $dataDisk));
    Assert::same('/var/lib/churchcrm/TaxSignatures', TaxSignatureService::CONTAINER_DIRECTORY);
} finally {
    unlink("$dir/linked");
    unlink("$dir/other");
    rmdir($dataDisk);
    rmdir("$dir/data");
    rmdir($elsewhere);
    rmdir("$dir/plain");
    rmdir($dir);
}
