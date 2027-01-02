<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\ChurchLogoService;
use Tester\Assert;

require_once dirname(__DIR__, 2) . '/bootstrap.php';

$dir = sys_get_temp_dir() . '/crm-logo-path-' . bin2hex(random_bytes(6));
mkdir("$dir/app/Images/Church", 0700, true);
mkdir("$dir/persistent", 0700);
SystemURLs::init('/', [], "$dir/app");
$logo = "$dir/app/Images/Church/church-logo.png";
$legacy = "$dir/app/Images/church-logo.png";

try {
    Assert::same($logo, ChurchLogoService::getLogoPath());

    file_put_contents($logo, 'logo');
    Assert::same($logo, ChurchLogoService::getLogoPath());
    unlink($logo);

    symlink("$dir/persistent/church-logo.png", $logo);
    Assert::same("$dir/persistent/church-logo.png", ChurchLogoService::getLogoPath());
    unlink($logo);

    symlink('../../persistent/church-logo.png', $logo);
    Assert::same($logo, ChurchLogoService::getLogoPath());
    unlink($logo);

    file_put_contents($legacy, 'old logo');
    Assert::same($logo, ChurchLogoService::getLogoPath());
    Assert::false(file_exists($legacy));
    Assert::same('old logo', file_get_contents($logo));
} finally {
    exec('rm -rf ' . escapeshellarg($dir));
}
