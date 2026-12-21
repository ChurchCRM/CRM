<?php

declare(strict_types=1);

use ChurchCRM\model\ChurchCRM\FamilyCustomMaster;
use ChurchCRM\Service\CustomFieldService;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;
use Tester\Assert;

require dirname(__DIR__, 2) . '/integration/bootstrap.php';

$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$schemas = [];

$newDatabase = static function () use ($dsn, $admin, $user, $password, &$schemas): PDO {
    $name = 'custom_field_skip_test_' . bin2hex(random_bytes(6));
    $admin->exec("CREATE DATABASE `$name`");
    $schemas[] = $name;
    $db = new PDO($dsn . ';dbname=' . $name, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    // Minimal copies of the install-schema tables the service touches (same
    // shape as CustomFieldDefinitionServiceTest).
    foreach ([
        "CREATE TABLE `person_custom_master` (
          `custom_Order` smallint(6) NOT NULL default '0',
          `custom_Field` varchar(5) NOT NULL default '',
          `custom_Name` varchar(40) NOT NULL default '',
          `custom_Special` mediumint(8) unsigned default NULL,
          `custom_FieldSec` tinyint(4) NOT NULL,
          `type_ID` tinyint(4) NOT NULL default '0',
          PRIMARY KEY (`custom_Field`)
        ) ENGINE=InnoDB",
        "CREATE TABLE `family_custom_master` (
          `fam_custom_Order` smallint(6) NOT NULL default '0',
          `fam_custom_Field` varchar(5) NOT NULL default '',
          `fam_custom_Name` varchar(40) NOT NULL default '',
          `fam_custom_Special` mediumint(8) unsigned default NULL,
          `fam_custom_FieldSec` tinyint(4) NOT NULL default '1',
          `type_ID` tinyint(4) NOT NULL default '0',
          PRIMARY KEY (`fam_custom_Field`)
        ) ENGINE=InnoDB",
        "CREATE TABLE `person_custom` (
          `per_ID` mediumint(9) NOT NULL default '0',
          PRIMARY KEY (`per_ID`)
        ) ENGINE=InnoDB",
        "CREATE TABLE `family_custom` (
          `fam_ID` mediumint(9) NOT NULL default '0',
          PRIMARY KEY (`fam_ID`)
        ) ENGINE=InnoDB",
        "CREATE TABLE `list_lst` (
          `lst_ID` mediumint(8) unsigned NOT NULL default '0',
          `lst_OptionID` mediumint(8) unsigned NOT NULL default '0',
          `lst_OptionSequence` tinyint(3) unsigned NOT NULL default '0',
          `lst_OptionName` varchar(50) NOT NULL default '',
          PRIMARY KEY (`lst_ID`, `lst_OptionID`)
        ) ENGINE=InnoDB",
    ] as $sql) {
        $db->exec($sql);
    }
    $container = Propel::getServiceContainer();
    $container->closeConnections();
    $container->setAdapterClass('default', 'mysql');
    $manager = new ConnectionManagerSingle('default');
    $manager->setConfiguration(['dsn' => $dsn . ';dbname=' . $name, 'user' => $user, 'password' => $password]);
    $container->setConnectionManager($manager);
    $container->setDefaultDatasource('default');
    Propel::disableInstancePooling();
    require APP_ROOT . '/ChurchCRM/Config/PropelDatabaseMap.php';

    return $db;
};

try {
    Assert::true(CustomFieldService::isValidColumnName('c1'));
    Assert::true(CustomFieldService::isValidColumnName('c23'));
    Assert::false(CustomFieldService::isValidColumnName('C1'), 'an uppercase column is not usable');
    Assert::false(CustomFieldService::isValidColumnName(''), 'an empty column is not usable');
    Assert::false(CustomFieldService::isValidColumnName('legacy'), 'a legacy name is not usable');

    // Family: one valid definition and one stored in a legacy format (#13946).
    $db = $newDatabase();
    (new FamilyCustomMaster())
        ->setField('c1')
        ->setOrder(1)
        ->setName('Parking Permit')
        ->setFieldSecurity(1)
        ->setTypeId(3)
        ->save();
    $db->exec('ALTER TABLE `family_custom` ADD COLUMN `c1` varchar(50) DEFAULT NULL');
    $db->exec("INSERT INTO `family_custom_master` (`fam_custom_Order`, `fam_custom_Field`, `fam_custom_Name`, `fam_custom_FieldSec`, `type_ID`) VALUES (2, 'C1', 'Legacy Field', 1, 3)");
    $db->exec("INSERT INTO `family_custom` (`fam_ID`, `c1`) VALUES (1, 'A-123')");

    $service = new CustomFieldService();
    $skipped = $service->skippedFamilyFields();
    Assert::same(1, count($skipped), 'only the malformed family definition is skipped');
    Assert::same('family', $skipped[0]['scope']);
    Assert::same('C1', $skipped[0]['column']);
    Assert::same('Legacy Field', $skipped[0]['name']);

    // The stored-value scan used by deletes must not fail on the malformed
    // definition, and still reports the valid field's stored values.
    Assert::same([[1, 'c1']], $service->storedFamilyValueKeys([1]));

    // Reading family values must not throw with a malformed definition present.
    Assert::same([], $service->getFamilyValues(1));

    // Person: a definition row whose stored field name is empty.
    $db->exec("INSERT INTO `person_custom_master` (`custom_Order`, `custom_Field`, `custom_Name`, `custom_FieldSec`, `type_ID`) VALUES (1, '', 'Nameless Field', 1, 3)");
    $skippedPerson = $service->skippedPersonFields();
    Assert::same(1, count($skippedPerson), 'only the malformed person definition is skipped');
    Assert::same('person', $skippedPerson[0]['scope']);
    Assert::same('', $skippedPerson[0]['column']);
    Assert::same('Nameless Field', $skippedPerson[0]['name']);
} finally {
    Propel::getServiceContainer()->closeConnections();
    foreach ($schemas as $schema) {
        $admin->exec("DROP DATABASE `$schema`");
    }
}
