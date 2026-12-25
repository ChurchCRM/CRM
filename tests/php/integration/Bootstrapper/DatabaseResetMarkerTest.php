<?php

declare(strict_types=1);

use ChurchCRM\Bootstrapper;
use ChurchCRM\Utils\SetupOwner;
use Propel\Runtime\Propel;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tester\Assert;

require dirname(__DIR__, 2) . '/integration/bootstrap.php';

$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
preg_match('/host=([^;]+)/', $dsn, $host);
preg_match('/port=(\d+)/', $dsn, $port);
$admin = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$name = 'reset_marker_' . bin2hex(random_bytes(6));
$admin->exec("CREATE DATABASE `$name`");
$tables = static fn (): int => (int) $admin->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '$name'")->fetchColumn();
$handover = new ReflectionProperty(SetupOwner::class, 'path');
$writable = sys_get_temp_dir() . '/reset-marker-' . bin2hex(random_bytes(6)) . '.php';
$unwritable = sys_get_temp_dir() . '/no-such-directory-' . bin2hex(random_bytes(6)) . '/SetupOwner.php';
putenv('CHURCHCRM_ADMIN_PASSWORD');

try {
    // An empty database is installed by the bootstrap.
    Bootstrapper::init($host[1], $port[1] ?? null, $user, $password, $name, '', false, ['http://localhost/']);
    (new ReflectionProperty(Bootstrapper::class, 'installedByWizard'))->setValue(null, true);
    $installed = $tables();

    // The real route, on a wizard install that cannot save the marker.
    $handover->setValue(null, $unwritable);
    $app = AppFactory::create();
    require APP_ROOT . '/admin/routes/api/database.php';
    $response = $app->handle((new ServerRequestFactory())->createServerRequest('DELETE', 'http://localhost/api/database/reset'));
    Assert::same(500, $response->getStatusCode());
    Assert::contains('Nothing was deleted', (string) $response->getBody());
    Assert::same($installed, $tables(), 'no table was dropped');

    // A reset that fails with tables still there leaves no marker behind.
    $handover->setValue(null, $writable);
    Assert::exception(static fn () => Bootstrapper::runDatabaseReset(static function (): never {
        Assert::true(SetupOwner::seededLoginAllowed(), 'the marker is saved before the drops');
        throw new RuntimeException('drop failed');
    }), RuntimeException::class, 'drop failed');
    Assert::false(is_file($writable));

    // A view left behind counts as much as a table.
    Bootstrapper::runDatabaseReset(static function () use ($admin, $name): void {
        $admin->exec("DROP DATABASE `$name`");
        $admin->exec("CREATE DATABASE `$name`");
        $admin->exec("CREATE VIEW `$name`.left_behind AS SELECT 1 AS one");
        Propel::getConnection()->exec("USE `$name`");
    });
    Assert::false(is_file($writable));

    // Tables that cannot be listed afterwards leave no marker either.
    Assert::exception(static fn () => Bootstrapper::runDatabaseReset(static function () use ($admin, $name): void {
        $admin->exec("DROP DATABASE `$name`");
    }), PDOException::class);
    Assert::false(is_file($writable));
    $admin->exec("CREATE DATABASE `$name`");

    // Emptied: the marker stays for the next install.
    Bootstrapper::runDatabaseReset(static function () use ($admin, $name): void {
        $admin->exec("DROP DATABASE `$name`");
        $admin->exec("CREATE DATABASE `$name`");
        Propel::getConnection()->exec("USE `$name`");
    });
    Assert::true(SetupOwner::seededLoginAllowed());
} finally {
    Propel::getServiceContainer()->closeConnections();
    $admin->exec("DROP DATABASE IF EXISTS `$name`");
    if (is_file($writable)) {
        unlink($writable);
    }
}
