<?php

/**
 * Disable racing disable / role removal, two real connections (#11119).
 *
 * The last-administrator sign-in safeguard must serialize with itself
 * and with administrator role saves: two administrators disabling each
 * other's sign-in, or a disable racing a role removal, must not leave
 * nobody able to sign in as administrator. Each scenario holds the
 * first change uncommitted on this connection while a child process on
 * a second connection attempts the competing change; the child must
 * wait on the administrator role lock and then be refused from
 * committed state. Modeled on UserRoleLastAdminRaceTest.
 */

require dirname(__DIR__, 2) . '/integration/bootstrap.php';

use ChurchCRM\Bootstrapper;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\model\ChurchCRM\UserQuery;
use ChurchCRM\Service\PersonSignInService;
use ChurchCRM\Service\UserRoleService;
use ChurchCRM\SystemConfig;
use ChurchCRM\SystemURLs;
use ChurchCRM\Utils\SQLUtils;
use Propel\Runtime\Propel;
use Tester\Assert;

$host = getenv('UPGRADE_TEST_DB_HOST') ?: '127.0.0.1';
$port = getenv('UPGRADE_TEST_DB_PORT') ?: '3306';
$dbUser = getenv('UPGRADE_TEST_DB_USER') ?: 'root';
$dbPass = getenv('UPGRADE_TEST_DB_PASS') ?: '';
$schema = 'churchcrm_test_signin_race_' . bin2hex(random_bytes(4));

$connect = static function (string $schema) use ($host, $port, $dbUser, $dbPass): void {
    Bootstrapper::init($host . ':' . $port, $dbUser, $dbPass, $schema);
    $container = Propel::getServiceContainer();
    $container->setAdapterClass('default', 'mysql');
    $container->setConnectionManager('default', new \Propel\Runtime\Connection\ConnectionManagerSingle());
    $manager = $container->getConnectionManager('default');
    $manager->setConfiguration([
        'dsn' => "mysql:host={$host};port={$port};dbname={$schema};charset=utf8mb4",
        'user' => $dbUser,
        'password' => $dbPass,
        'settings' => ['charset' => 'utf8mb4'],
    ]);
    SystemURLs::init('/test', '', 'http://localhost');
    SystemConfig::init();
    // Make any snapshot regression bite here rather than silently pass.
    Propel::getWriteConnection('default')->exec('SET SESSION innodb_snapshot_isolation = ON');
};

// Child process: attempts the competing change as administrator 3
// against administrator 2, on its own connection.
if (($argv[1] ?? '') === 'child') {
    $connect($argv[2]);
    $login = static fn (int $id) => UserQuery::create()->findPk($id);
    echo "ready\n";
    flush();
    try {
        if (($argv[3] ?? 'disable') === 'remove-role') {
            $con = Propel::getWriteConnection('default');
            $con->transaction(static function () use ($con, $login): void {
                (new UserRoleService())->saveRoles($login(3), $login(2), [], null, $con);
            });
            echo "removed\n";
        } else {
            (new PersonSignInService())->disable(PersonQuery::create()->findPk(2), $login(3), 'race test');
            echo "disabled\n";
        }
    } catch (Throwable $e) {
        echo 'REFUSED ' . $e->getCode() . ' ' . $e->getMessage() . "\n";
    }
    exit(0);
}

$pdo = new PDO("mysql:host={$host};port={$port}", $dbUser, $dbPass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);
$pdo->exec("DROP DATABASE IF EXISTS `{$schema}`");
$pdo->exec("CREATE DATABASE `{$schema}` CHARACTER SET utf8mb4");
register_shutdown_function(static function () use ($pdo, $schema): void {
    $pdo->exec("DROP DATABASE IF EXISTS `{$schema}`");
});
$pdo->exec("USE `{$schema}`");

try {
    SQLUtils::sqlImport(APP_ROOT . '/mysql/install/Install.sql', $pdo);

    // Two sign-in-capable administrators (2 and 3) and nobody else.
    // No person_signin row means sign-in is enabled.
    $pdo->exec("INSERT INTO person_per (per_ID, per_FirstName, per_LastName, per_fam_ID) VALUES (2, 'Admin', 'Two', 1), (3, 'Admin', 'Three', 1)");
    $pdo->exec('CREATE TEMPORARY TABLE user_copy AS SELECT * FROM user_usr WHERE usr_per_ID = 1');
    $pdo->exec('UPDATE user_copy SET usr_per_ID = 2, usr_IsOwner = 0');
    $pdo->exec('INSERT INTO user_usr SELECT * FROM user_copy');
    $pdo->exec('UPDATE user_copy SET usr_per_ID = 3');
    $pdo->exec('INSERT INTO user_usr SELECT * FROM user_copy');
    $pdo->exec('DROP TEMPORARY TABLE user_copy');
    $pdo->exec('UPDATE user_usr SET usr_IsOwner = 0');
    $adminRole = (int) $pdo->query("SELECT rol_ID FROM role_rol WHERE rol_key = 'administrator'")->fetchColumn();
    Assert::true($adminRole > 0, 'administrator role seeded by Install.sql');
    $pdo->exec('DELETE FROM user_role_uro');
    $stmt = $pdo->prepare('INSERT INTO user_role_uro (uro_usr_per_ID, uro_rol_ID) VALUES (2, ?), (3, ?)');
    $stmt->execute([$adminRole, $adminRole]);
    $pdo->exec('DELETE FROM person_signin WHERE psi_per_ID IN (2, 3)');

    $connect($schema);
    $login = static fn (int $id) => UserQuery::create()->findPk($id);
    $con = Propel::getWriteConnection('default');

    $reset = static function () use ($pdo, $adminRole): void {
        $pdo->exec('DELETE FROM person_signin WHERE psi_per_ID IN (2, 3)');
        $stmt = $pdo->prepare('INSERT IGNORE INTO user_role_uro (uro_usr_per_ID, uro_rol_ID) VALUES (2, ?), (3, ?)');
        $stmt->execute([$adminRole, $adminRole]);
    };
    $disabled = static fn (): array => array_map('intval', $pdo->query('SELECT psi_per_ID FROM person_signin WHERE psi_per_ID IN (2, 3) AND psi_signin_disabled = 1 ORDER BY psi_per_ID')->fetchAll(PDO::FETCH_COLUMN));

    $scenarios = [
        // [label, parent change, child scenario, expected disabled ids]
        ['disable vs disable', 'disable', 'disable', [3]],
        ['disable vs role removal', 'disable', 'remove-role', [3]],
        ['role removal vs disable', 'remove-role', 'disable', []],
    ];

    foreach ($scenarios as [$label, $parentChange, $childScenario, $expectedDisabled]) {
        $reset();

        // First change, held uncommitted on this connection.
        $con->beginTransaction();
        if ($parentChange === 'disable') {
            (new PersonSignInService())->disable(PersonQuery::create()->findPk(3), $login(2), 'race test', $con);
        } else {
            (new UserRoleService())->saveRoles($login(2), $login(3), [], null, $con);
        }

        $child = proc_open(
            [PHP_BINARY, __FILE__, 'child', $schema, $childScenario],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        Assert::type('resource', $child);
        Assert::same("ready\n", fgets($pipes[1]), $label . ': child reached the competing change');

        usleep(700_000);
        $status = proc_get_status($child);
        Assert::true($status['running'], $label . ': competing change must wait on the administrator lock');

        $con->commit();
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($child);

        Assert::contains('REFUSED', $out . $err, $label . ': competing change must be refused, got: ' . $out . $err);
        if ($childScenario === 'disable') {
            Assert::contains('REFUSED 403', $out . $err, $label . ': refused disable must be 403, got: ' . $out . $err);
        }
        Assert::same($expectedDisabled, $disabled(), $label . ': final disabled sign-ins');
    }
} finally {
    $pdo->exec("DROP DATABASE IF EXISTS `{$schema}`");
}
