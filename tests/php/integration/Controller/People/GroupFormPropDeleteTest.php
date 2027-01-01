<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\ConfigQuery;
use ChurchCRM\Utils\SQLUtils;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Tester\Assert;

require dirname(__DIR__, 3) . '/integration/bootstrap.php';

// Not a Cypress spec: no route can make the column drop fail or give two properties one column.
$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$schema = 'group_prop_test_' . bin2hex(random_bytes(6));

try {
    $admin->exec("CREATE DATABASE `$schema`");
    $db = new PDO($dsn . ';dbname=' . $schema, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    SQLUtils::sqlImport(APP_ROOT . '/mysql/install/Install.sql', $db);
    $container = Propel::getServiceContainer();
    $container->closeConnections();
    $container->setAdapterClass('default', 'mysql');
    $manager = new ConnectionManagerSingle('default');
    $manager->setConfiguration(['dsn' => $dsn . ';dbname=' . $schema, 'user' => $user, 'password' => $password]);
    $container->setConnectionManager($manager);
    $container->setDefaultDatasource('default');
    Propel::disableInstancePooling();
    require APP_ROOT . '/ChurchCRM/Config/PropelDatabaseMap.php';
    SystemURLs::init('', [], APP_ROOT);
    SystemConfig::init(ConfigQuery::create()->find());

    $app = AppFactory::create();
    require APP_ROOT . '/api/routes/people/groups-form-props.php';

    /** Adds a group with one value in c1, and one drop-down property on c1 per list id. */
    $addGroup = static function (int $groupId, array $listIds) use ($db): void {
        $db->exec("INSERT INTO `group_grp` (`grp_ID`, `grp_Name`, `grp_hasSpecialProps`) VALUES ($groupId, 'Group $groupId', 1)");
        $db->exec("CREATE TABLE `groupprop_$groupId` (`per_ID` mediumint(8) unsigned NOT NULL, `c1` mediumint(8) unsigned DEFAULT NULL, PRIMARY KEY (`per_ID`)) ENGINE=InnoDB");
        $db->exec("INSERT INTO `groupprop_$groupId` (`per_ID`, `c1`) VALUES (1, 2)");
        foreach ($listIds as $index => $listId) {
            $propId = $index + 1;
            $db->exec("INSERT INTO `groupprop_master` (`grp_ID`, `prop_ID`, `prop_Field`, `prop_Name`, `type_ID`, `prop_Special`) VALUES ($groupId, $propId, 'c1', 'List $listId', 12, $listId)");
            $db->exec("INSERT INTO `list_lst` (`lst_ID`, `lst_OptionID`, `lst_OptionSequence`, `lst_OptionName`) VALUES ($listId, 1, 1, 'Red'), ($listId, 2, 2, 'Blue')");
        }
    };
    $deleteFirstProp = static fn (int $groupId): int => deleteGroupFormProp(
        (new ServerRequestFactory())->createServerRequest('DELETE', '/')->withParsedBody(['field' => 'c1']),
        new Response(),
        ['groupId' => (string) $groupId, 'propId' => '1'],
    )->getStatusCode();
    $optionCount = static fn (int $listId): int => (int) $db->query("SELECT COUNT(*) FROM `list_lst` WHERE `lst_ID` = $listId")->fetchColumn();
    $definitions = static fn (int $groupId): array => $db->query("SELECT `prop_ID`, `prop_Special` FROM `groupprop_master` WHERE `grp_ID` = $groupId ORDER BY `prop_ID`")->fetchAll(PDO::FETCH_NUM);
    $hasColumn = static fn (int $groupId): bool => $db->query("SHOW COLUMNS FROM `groupprop_$groupId` LIKE 'c1'")->fetch() !== false;

    // The value table is gone, so the column drop fails and nothing else may be deleted.
    $addGroup(501, [9001]);
    $db->exec('DROP TABLE `groupprop_501`');
    Assert::exception(static fn () => $deleteFirstProp(501), RuntimeException::class, 'Custom field value table does not exist: groupprop_501');
    Assert::same(2, $optionCount(9001), 'the drop-down options survive a failed column drop');
    Assert::equal([[1, 9001]], $definitions(501), 'the definition survives a failed column drop');

    // The column went in an earlier attempt that stopped there: the retry finishes.
    $addGroup(502, [9002]);
    $db->exec('ALTER TABLE `groupprop_502` DROP COLUMN `c1`');
    Assert::same(200, $deleteFirstProp(502));
    Assert::same(0, $optionCount(9002), 'the retry removes the drop-down options');
    Assert::same([], $definitions(502), 'the retry removes the definition');

    // Older numbering could give two properties one column: it stays until the last one goes.
    $addGroup(503, [9003, 9004]);
    Assert::same(200, $deleteFirstProp(503));
    Assert::same(2, (int) $db->query('SELECT `c1` FROM `groupprop_503` WHERE `per_ID` = 1')->fetchColumn(), 'a shared column keeps its values');
    Assert::same(0, $optionCount(9003), 'the deleted property loses its own options');
    Assert::same(2, $optionCount(9004), 'the other property keeps its options');
    Assert::equal([[1, 9004]], $definitions(503), 'the other property moves up one place');

    Assert::same(200, $deleteFirstProp(503));
    Assert::false($hasColumn(503), 'the column goes with the last property that uses it');
    Assert::same(0, $optionCount(9004), 'the last property loses its options');
    Assert::same([], $definitions(503), 'no definition is left');

    // A drop-down whose list is a reserved list (group types, list 3) keeps that list.
    $addGroup(504, []);
    $db->exec("INSERT INTO groupprop_master (grp_ID, prop_ID, prop_Field, prop_Name, type_ID, prop_Special) VALUES (504, 1, 'c1', 'Points at group types', 12, 3)");
    $groupTypeOptions = $optionCount(3);
    Assert::true($groupTypeOptions > 0, 'the install seeds group types in list 3');
    Assert::same(200, $deleteFirstProp(504));
    Assert::same($groupTypeOptions, $optionCount(3), 'deleting the field keeps the reserved group-type list');

    // A drop-down whose list another group's field also uses keeps that list.
    $addGroup(505, [9005]);
    $addGroup(506, []);
    $db->exec("INSERT INTO groupprop_master (grp_ID, prop_ID, prop_Field, prop_Name, type_ID, prop_Special) VALUES (506, 1, 'c1', 'Shares list 9005', 12, 9005)");
    Assert::same(200, $deleteFirstProp(505));
    Assert::same(2, $optionCount(9005), 'a list another group field uses survives');
    Assert::same(200, $deleteFirstProp(506));
    Assert::same(0, $optionCount(9005), 'the last field that uses the list removes it');

} finally {
    Propel::getServiceContainer()->closeConnections();
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
}
