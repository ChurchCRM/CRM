<?php

declare(strict_types=1);

use Tester\Assert;

require dirname(__DIR__, 3) . '/bootstrap.php';

$render = function (): string {
    $sRootPath = '';
    $dbVersion = '7.10.0';
    $softwareVersion = '7.10.0';
    $restoreUndone = true;
    ob_start();
    require APP_ROOT . '/external/templates/system-db-update.php';

    return (string) ob_get_clean();
};

$page = $render();
Assert::contains('upgrading it to this version of ChurchCRM failed', $page);
Assert::contains('Your previous data was put back, so ChurchCRM works as before.', $page);
Assert::notContains('7.10.0', $page);
Assert::notContains('ChurchCRM%20Version', $page);
