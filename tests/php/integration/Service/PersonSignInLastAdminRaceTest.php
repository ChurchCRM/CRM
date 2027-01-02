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

require __DIR__ . '/../../vendor/autoload.php';

use ChurchCRM\Bootstrapper;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\model\ChurchCRM\UserQuery;
use ChurchCRM\Service\PersonSignInService;
use ChurchCRM\Service\UserRoleService;
use Propel\Runtime\Propel;
use Tester\Assert;

$schema = 'churchcrm_test_person_signin_race_' . bin2hex(random_bytes(4));

$connect = static function (string $schema): PDO {
    $host = getenv('DB_SERVER_NAME') ?: 'localhost';
    $port = getenv('DB_SERVER_PORT') ?: '3306';
    $user = getenv('DB_USER') ?: 'root';
    $password = getenv('DB_PASSWORD') ?: '';
    $pdo = new PDO("mysql:host={$host};port={$port}", $user, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
    $pdo->exec("USE `{$schema}`");

    return $pdo;
};

$boot = static function (string $schema) use ($connect): void {
    $host = getenv('DB_SERVER_NAME') ?: 'localhost';
    $port = getenv('DB_SERVER_PORT') ?: '3306';
    $user = getenv('DB_USER') ?: 'root';
    $password = getenv('DB_PASSWORD') ?: '';
    Bootstrapper::init($host . ':' . $port, $user, $password, $schema);
};

// Child process: attempts the competing change as administrator 3
// against administrator 2, on its own connection.
if (($argv[1] ?? '') === 'child') {
    $boot($argv[2]);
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

$admin = new PDO(
    'mysql:host=' . (getenv('DB_SERVER_NAME') ?: 'localhost') . ';port=' . (getenv('DB_SERVER_PORT') ?: '3306'),
    getenv('DB_USER') ?: 'root',
    getenv('DB_PASSWORD') ?: '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
$admin->exec("CREATE DATABASE `{$schema}` CHARACTER SET utf8mb4");
register_shutdown_function(static function () use ($admin, $schema): void {
    $admin->exec("DROP DATABASE IF EXISTS `{$schema}`");
});

try {
    $installSql = file_get_contents(__DIR__ . '/../../../src/mysql/install/Install.sql');
    Assert::type('string', $installSql);
    $db = $connect($schema);
    $db->exec($installSql);

    // Two sign-in-capable administrators (2 and 3) and nobody else.
    // No person_signin row means sign-in is enabled.
    $db->exec("INSERT INTO person_person (per_ID, per_FirstName, per_LastName, per_fam_ID) VALUES (2, 'Admin', 'Two', 1), (3, 'Admin', 'Three', 1)");
    $db->exec('INSERT INTO user_usr (usr_per_ID, usr_Password, usr_NeedPasswordChange, usr_LastLogin, usr_FailedLogins, usr_TwoFactorAuthSecret, usr_TwoFactorAuthRecoveryCodes, usr_IsOwner) SELECT per_ID, usr_Password, 0, usr_LastLogin, 0, NULL, NULL, 0 FROM person_person JOIN user_usr ON usr_per_ID = 1 WHERE per_ID IN (2, 3)');
    $db->exec('UPDATE user_usr SET usr_IsOwner = 0');
    $adminRole = (int) $db->query("SELECT rol_ID FROM role_rol WHERE rol_key = 'administrator'")->fetchColumn();
    Assert::true($adminRole > 0, 'administrator role seeded by Install.sql');
    $db->exec('DELETE FROM user_role_ura');
    $stmt = $db->prepare('INSERT INTO user_role_ura (ura_usr_per_ID, ura_rol_ID) VALUES (2, ?), (3, ?)');
    $stmt->execute([$adminRole, $adminRole]);
    $db->exec('DELETE FROM person_signin WHERE psi_per_ID IN (2, 3)');

    $boot($schema);
    $login = static fn (int $id) => UserQuery::create()->findPk($id);
    $con = Propel::getWriteConnection('default');

    $reset = static function () use ($db, $adminRole): void {
        $db->exec('DELETE FROM person_signin WHERE psi_per_ID IN (2, 3)');
        $stmt = $db->prepare('INSERT IGNORE INTO user_role_ura (ura_usr_per_ID, ura_rol_ID) VALUES (2, ?), (3, ?)');
        $stmt->execute([$adminRole, $adminRole]);
    };
    $disabled = static fn (): array => array_map('intval', $db->query('SELECT psi_per_ID FROM person_signin WHERE psi_per_ID IN (2, 3) AND psi_signin_disabled = 1 ORDER BY psi_per_ID')->fetchAll(PDO::FETCH_COLUMN));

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
    $admin->exec("DROP DATABASE IF EXISTS `{$schema}`");
}
