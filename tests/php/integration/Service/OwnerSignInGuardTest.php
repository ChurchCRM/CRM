<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\ConfigQuery;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\model\ChurchCRM\UserQuery;
use ChurchCRM\Service\FamilyStatusService;
use ChurchCRM\Service\PersonMergeService;
use ChurchCRM\Service\PersonService;
use ChurchCRM\Utils\SQLUtils;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;
use Tester\Assert;

require dirname(__DIR__) . '/bootstrap.php';

// The Owner's sign-in stays open: the Owner cannot be marked deceased, deactivated with their
// family, or given a deceased date by a merge, even when other administrators can still sign in.

$dsn = getenv('UPGRADE_TEST_DSN');
$dbUser = getenv('UPGRADE_TEST_USER');
$dbPassword = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $dbUser, $dbPassword);
$schema = 'owner_guard_test_' . bin2hex(random_bytes(6));
$admin->exec("CREATE DATABASE `$schema` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$container = Propel::getServiceContainer();

try {
    $manager = new ConnectionManagerSingle('default');
    $manager->setConfiguration(['dsn' => $dsn . ';dbname=' . $schema . ';charset=utf8mb4', 'user' => $dbUser, 'password' => $dbPassword]);
    $container->setAdapterClass('default', 'mysql');
    $container->setConnectionManager($manager);
    $container->setDefaultDatasource('default');
    require APP_ROOT . '/ChurchCRM/Config/PropelDatabaseMap.php';

    $connection = Propel::getWriteConnection('default');
    SQLUtils::sqlImport(APP_ROOT . '/mysql/install/Install.sql', $connection);
    SystemURLs::init('', [], APP_ROOT);
    SystemConfig::init(ConfigQuery::create()->find());
    $connection->exec("INSERT INTO version_ver (ver_version) SELECT '7.9.1' WHERE NOT EXISTS (SELECT 1 FROM version_ver)");
    $_SESSION = [];
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    Propel::disableInstancePooling();

    // Person 1 is the seeded administrator and becomes the Owner. Persons 2 and 3 are other
    // administrators in the same family, so the Owner is never the last one who can sign in.
    $connection->exec("INSERT INTO family_fam (fam_ID, fam_Name, fam_DateEntered) VALUES (900, 'Owner Guard', NOW())");
    $connection->exec('UPDATE person_per SET per_fam_ID = 900 WHERE per_ID = 1');
    foreach ([2, 3, 4] as $id) {
        $connection->exec("INSERT INTO person_per (per_ID, per_FirstName, per_LastName, per_fam_ID, per_DateEntered) VALUES ($id, 'Person', '$id', 900, NOW())");
    }
    foreach ([2, 3] as $id) {
        $connection->exec("INSERT INTO user_usr (usr_per_ID, usr_UserName, usr_Password) VALUES ($id, 'admin$id', 'x')");
    }
    $connection->exec('UPDATE user_usr SET usr_IsOwner = 1 WHERE usr_per_ID = 1');
    $roleId = (int) $connection->query("SELECT rol_ID FROM role_rol WHERE rol_Key = 'administrator'")->fetchColumn();
    if ($roleId === 0) {
        $connection->exec("INSERT INTO role_rol (rol_Key, rol_Name, rol_Kind) VALUES ('administrator', 'Administrator', 'builtin')");
        $roleId = (int) $connection->lastInsertId();
    }
    foreach ([1, 2, 3] as $id) {
        $connection->exec("INSERT IGNORE INTO user_role_uro (uro_usr_ID, uro_rol_ID, uro_AssignedAt) VALUES ($id, $roleId, NOW())");
    }

    $editor = UserQuery::create()->findPk(2);

    $fields = static fn (bool $deceased): array => [
        'externalId' => '', 'lastName' => 'Owner', 'birthMonth' => '', 'birthDay' => '', 'birthYear' => '',
        'email' => '', 'workEmail' => '', 'homePhone' => '', 'familyId' => 900, 'city' => '', 'state' => '',
        'zip' => '', 'country' => '', 'isDeceased' => $deceased,
    ];

    // Marking the Owner deceased is refused; another administrator is not.
    $errors = (new PersonService())->validateRecord(PersonQuery::create()->findPk(1), $fields(true), $editor);
    Assert::same(gettext('The Owner cannot be marked deceased.'), $errors['dateDeceased'] ?? null);
    $errors = (new PersonService())->validateRecord(PersonQuery::create()->findPk(3), $fields(true), $editor);
    Assert::false(isset($errors['dateDeceased']));

    // Deactivating the family keeps the Owner active.
    (new FamilyStatusService())->setFamilyActive(FamilyQuery::create()->findPk(900), false, $editor);
    Assert::null(PersonQuery::create()->findPk(1)->getDateDeactivated());
    Assert::notNull(PersonQuery::create()->findPk(3)->getDateDeactivated());
    Assert::notNull(PersonQuery::create()->findPk(4)->getDateDeactivated());

    // A merge that would copy a deceased date onto the Owner is blocked.
    $connection->exec("UPDATE person_per SET per_DateDeceased = '2026-01-01' WHERE per_ID = 4");
    $preview = (new PersonMergeService())->preview(PersonQuery::create()->findPk(1), PersonQuery::create()->findPk(4), 2);
    $text = json_encode($preview);
    Assert::contains('whose login is the Owner', $text);
    $preview = (new PersonMergeService())->preview(PersonQuery::create()->findPk(3), PersonQuery::create()->findPk(4), 2);
    Assert::notContains('whose login is the Owner', json_encode($preview));
} finally {
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
}
