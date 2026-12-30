<?php

declare(strict_types=1);

use ChurchCRM\Bootstrapper;
use ChurchCRM\dto\SystemURLs;
use Monolog\Logger;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

SystemURLs::init('', [], APP_ROOT);
(new ReflectionProperty(Bootstrapper::class, 'bootStrapLogger'))->setValue(null, new Logger('session-test'));

$sessionDirectory = sys_get_temp_dir() . '/crm-session-' . bin2hex(random_bytes(8));
mkdir($sessionDirectory, 0700);
session_save_path($sessionDirectory);

try {
    foreach ([1440 => 604800, 1209600 => 1209600, '2M' => 2097152] as $configured => $expected) {
        ini_set('session.gc_maxlifetime', (string) $configured);
        Bootstrapper::initSession();

        Assert::same(PHP_SESSION_ACTIVE, session_status());
        Assert::same((string) $expected, ini_get('session.gc_maxlifetime'));
        session_destroy();
    }
} finally {
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
    rmdir($sessionDirectory);
}
