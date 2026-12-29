<?php

declare(strict_types=1);

use Tester\Assert;

require dirname(__DIR__, 3) . '/bootstrap.php';

$render = function (bool $showVersions): string {
    $sRootPath = '';
    $dbVersion = '7.10.0';
    $softwareVersion = '7.10.0';
    $restoreUndone = true;
    ob_start();
    require APP_ROOT . '/external/templates/system-db-update.php';

    return (string) ob_get_clean();
};

$signedIn = $render(true);
Assert::contains('upgrading it to ChurchCRM 7.10.0 failed', $signedIn);
Assert::contains('Your previous data was put back, so ChurchCRM works as before.', $signedIn);

$visitor = $render(false);
Assert::contains('upgrading it to this version of ChurchCRM failed', $visitor);
Assert::contains('Your previous data was put back, so ChurchCRM works as before.', $visitor);
Assert::notContains('7.10.0', $visitor);
Assert::notContains('ChurchCRM%20Version', $visitor);
