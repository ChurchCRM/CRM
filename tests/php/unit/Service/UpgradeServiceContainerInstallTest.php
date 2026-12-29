<?php

declare(strict_types=1);

namespace ChurchCRM\Service;

use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

$isContainer = static function (?string $value): bool {
    unset($_ENV['CHURCHCRM_CONTAINER'], $_SERVER['CHURCHCRM_CONTAINER']);
    putenv($value === null ? 'CHURCHCRM_CONTAINER' : 'CHURCHCRM_CONTAINER=' . $value);

    return UpgradeService::isContainerInstall();
};

Assert::true($isContainer('1'));
Assert::true($isContainer(' 1 '));
Assert::false($isContainer(null));
Assert::false($isContainer(''));
Assert::false($isContainer('0'));

putenv('CHURCHCRM_CONTAINER');
$_SERVER['CHURCHCRM_CONTAINER'] = '1';
Assert::true(UpgradeService::isContainerInstall());
unset($_SERVER['CHURCHCRM_CONTAINER']);
