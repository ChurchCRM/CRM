<?php

declare(strict_types=1);

namespace ChurchCRM\Service;

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

SystemURLs::init('', [], APP_ROOT);

$configs = new \ReflectionProperty(SystemConfig::class, 'configs');
$isContainer = static function (string $source) use ($configs): bool {
    $item = new class($source) {
        public function __construct(private string $value) {}
        public function getValue(): string { return $this->value; }
        public function getType(): string { return 'internal'; }
    };
    $configs->setValue(null, ['sInstallSource' => $item]);

    return UpgradeService::isContainerInstall();
};

Assert::true($isContainer('docker'));
Assert::true($isContainer(' Docker '));
Assert::false($isContainer(''));
Assert::false($isContainer('wizard'));
Assert::false($isContainer('softaculous'));
