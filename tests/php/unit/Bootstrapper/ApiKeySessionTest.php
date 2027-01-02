<?php

declare(strict_types=1);

use ChurchCRM\Bootstrapper;
use ChurchCRM\dto\SystemURLs;
use Monolog\Logger;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

SystemURLs::init('', [], APP_ROOT);
(new ReflectionProperty(Bootstrapper::class, 'bootStrapLogger'))->setValue(null, new Logger('api-key-session-test'));

$sessionDirectory = sys_get_temp_dir() . '/crm-session-' . bin2hex(random_bytes(8));
mkdir($sessionDirectory, 0700);
session_save_path($sessionDirectory);

try {
    $_SERVER['HTTP_X_API_KEY'] = 'some-key';
    Bootstrapper::initSession();

    Assert::same(PHP_SESSION_NONE, session_status());
    Assert::same([], glob($sessionDirectory . '/sess_*'));
} finally {
    unset($_SERVER['HTTP_X_API_KEY']);
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
    rmdir($sessionDirectory);
}
