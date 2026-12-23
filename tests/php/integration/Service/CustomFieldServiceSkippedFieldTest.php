<?php

declare(strict_types=1);

use ChurchCRM\model\ChurchCRM\FamilyCustomMaster;
use ChurchCRM\Service\CustomFieldDefinitionService;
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
    // 'L1' is malformed and, unlike 'C1', cannot collide with 'c1' under the
    // case-insensitive collation the master table's primary key uses.
    $db->exec("INSERT INTO `family_custom_master` (`fam_custom_Order`, `fam_custom_Field`, `fam_custom_Name`, `fam_custom_FieldSec`, `type_ID`) VALUES (2, 'L1', 'Legacy Field', 1, 3)");
    $db->exec("INSERT INTO `family_custom` (`fam_ID`, `c1`) VALUES (1, 'A-123')");

    $service = new CustomFieldService();
    $skipped = $service->skippedFamilyFields();
    Assert::same(1, count($skipped), 'only the malformed family definition is skipped');
    Assert::same('family', $skipped[0]['scope']);
    Assert::same('L1', $skipped[0]['column']);
    Assert::same('Legacy Field', $skipped[0]['name']);

    // The stored-value scan backs destructive import removal, so it must refuse
    // while a definition is damaged instead of under-reporting stored values.
    Assert::exception(
        static fn () => $service->storedFamilyValueKeys([1]),
        InvalidArgumentException::class,
    );

    // A merge deletes the duplicate's values row, so it must refuse for the
    // same reason, at both the preview (compare) and execution steps.
    Assert::exception(
        static fn () => $service->compareFamilyValues(1, 2),
        InvalidArgumentException::class,
    );
    Assert::exception(
        static fn () => $service->mergeFamilyValues(1, 2, []),
        InvalidArgumentException::class,
    );

    // Reading family values must not throw with a malformed definition present.
    // (Unauthenticated here, so no field is visible and the result is empty;
    // the authenticated editor path is covered by the skip assertions above.)
    Assert::same([], $service->getFamilyValues(1));

    // Person: the stored-value scan still reports a valid field's values while
    // the person scope is clean.
    $db->exec("INSERT INTO `person_custom_master` (`custom_Order`, `custom_Field`, `custom_Name`, `custom_FieldSec`, `type_ID`) VALUES (1, 'c1', 'Membership Note', 1, 3)");
    $db->exec('ALTER TABLE `person_custom` ADD COLUMN `c1` varchar(50) DEFAULT NULL');
    $db->exec("INSERT INTO `person_custom` (`per_ID`, `c1`) VALUES (1, 'B-7')");
    Assert::same([[1, 'c1']], $service->storedPersonValueKeys([1]));

    // A directory preset save is allowed while the person scope is clean.
    $service->refuseDirectoryPresetSaveWhenFieldsSkipped();

    // Person: a definition row whose stored field name is empty.
    $db->exec("INSERT INTO `person_custom_master` (`custom_Order`, `custom_Field`, `custom_Name`, `custom_FieldSec`, `type_ID`) VALUES (2, '', 'Nameless Field', 1, 3)");
    $skippedPerson = $service->skippedPersonFields();
    Assert::same(1, count($skippedPerson), 'only the malformed person definition is skipped');
    Assert::same('person', $skippedPerson[0]['scope']);
    Assert::same('', $skippedPerson[0]['column']);
    Assert::same('Nameless Field', $skippedPerson[0]['name']);

    // With a damaged person definition present, a directory preset save must
    // refuse rather than silently drop the field's saved option.
    Assert::exception(
        static fn () => $service->refuseDirectoryPresetSaveWhenFieldsSkipped(),
        InvalidArgumentException::class,
    );

    // Repair: the family definition 'L1' has no physical column; the field is restored empty.
    $definitions = new CustomFieldDefinitionService();
    $legacy = $definitions->find('family', 'L1');
    $repaired = $definitions->repair($legacy);
    Assert::same(['column' => 'c2', 'carriedOver' => false], $repaired);
    Assert::null($definitions->find('family', 'L1'));
    Assert::same('Legacy Field', $definitions->find('family', 'c2')?->getName());
    Assert::same(['c1', 'c2'], array_slice($db->query('SHOW COLUMNS FROM `family_custom`')->fetchAll(PDO::FETCH_COLUMN), 1));
    Assert::same([], (new CustomFieldService())->skippedFamilyFields());
    Assert::exception(
        static fn () => $definitions->repair($definitions->find('family', 'c2')),
        InvalidArgumentException::class,
        'The custom field is not damaged: c2',
    );

    // Repair: the person definition has a physical old column whose values survive.
    $db->exec("DELETE FROM `person_custom_master` WHERE `custom_Field` = ''");
    $db->exec("INSERT INTO `person_custom_master` (`custom_Order`, `custom_Field`, `custom_Name`, `custom_FieldSec`, `type_ID`) VALUES (2, 'legacy', 'Old Note', 1, 3)");
    $db->exec('ALTER TABLE `person_custom` ADD COLUMN `legacy` varchar(50) DEFAULT NULL');
    $db->exec("UPDATE `person_custom` SET `legacy` = 'kept-value' WHERE `per_ID` = 1");
    $repaired = $definitions->repair($definitions->find('person', 'legacy'));
    Assert::same(['column' => 'c2', 'carriedOver' => true], $repaired);
    Assert::same('kept-value', $db->query('SELECT `c2` FROM `person_custom` WHERE `per_ID` = 1')->fetchColumn());
    Assert::same('B-7', $db->query('SELECT `c1` FROM `person_custom` WHERE `per_ID` = 1')->fetchColumn(), 'the healthy field keeps its values');
    Assert::same('Old Note', $definitions->find('person', 'c2')?->getName());
} finally {
    Propel::getServiceContainer()->closeConnections();
    foreach ($schemas as $schema) {
        $admin->exec("DROP DATABASE `$schema`");
    }
}
