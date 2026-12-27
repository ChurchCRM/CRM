<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\model\ChurchCRM\WhyCameQuery;
use ChurchCRM\Utils\SQLUtils;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;
use Tester\Assert;

require dirname(__DIR__) . '/bootstrap.php';

$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$legacySchema = 'parity_old_' . bin2hex(random_bytes(6));
$freshSchema = 'parity_new_' . bin2hex(random_bytes(6));

$useSchema = static function (string $schema) use ($dsn, $user, $password) {
    $container = Propel::getServiceContainer();
    $container->closeConnections();
    $manager = new ConnectionManagerSingle('default');
    $manager->setConfiguration(['dsn' => $dsn . ';dbname=' . $schema . ';charset=utf8mb4', 'user' => $user, 'password' => $password]);
    $container->setAdapterClass('default', 'mysql');
    $container->setConnectionManager($manager);
    $container->setDefaultDatasource('default');
    require_once APP_ROOT . '/ChurchCRM/Config/PropelDatabaseMap.php';
    $db = Propel::getWriteConnection('default');
    $db->exec("SET sql_mode=(SELECT REPLACE(REPLACE(@@sql_mode,'ONLY_FULL_GROUP_BY',''),'NO_ZERO_DATE',''))");

    return $db;
};

try {
    $admin->exec("CREATE DATABASE `$legacySchema` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $admin->exec("CREATE DATABASE `$freshSchema` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    SystemURLs::init('', [], APP_ROOT);
    $upgradePath = '/mysql/upgrade/7.9.3-legacy-schema-parity.php';
    $manifest = json_decode(file_get_contents(APP_ROOT . '/mysql/upgrade.json'), true, flags: JSON_THROW_ON_ERROR);
    Assert::contains($upgradePath, array_merge(...array_column($manifest, 'scripts')));
    $upgrade = static function () use ($upgradePath): void {
        require APP_ROOT . $upgradePath;
    };
    $optional = [
        'person_per.per_fam_ID', 'note_nte.nte_per_ID', 'note_nte.nte_fam_ID', 'fundraiser_fr.fr_fund_ID',
        'donateditem_di.di_donor_ID', 'donateditem_di.di_buyer_ID', 'paddlenum_pn.pn_per_ID',
        'events_event.event_type', 'events_event.location_id', 'events_event.primary_contact_person_id',
        'events_event.secondary_contact_person_id', 'event_types.type_grpid', 'kioskassginment_kasm.kasm_EventId',
    ];
    $shapes = static function ($db) use ($optional): array {
        $shape = [];
        foreach ($optional as $reference) {
            [$table, $column] = explode('.', $reference);
            $row = $db->query("SELECT IS_NULLABLE, IFNULL(COLUMN_DEFAULT, 'NULL'), COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$table' AND COLUMN_NAME = '$column'")->fetch(PDO::FETCH_NUM);
            $shape[$reference] = implode(' ', $row) . '; zeros ' . $db->query("SELECT COUNT(*) FROM `$table` WHERE `$column` = 0")->fetchColumn();
        }

        return $shape;
    };
    $defaults = static fn ($db): array => $db->query('SELECT ucfg_id, ucfg_name, ucfg_value, ucfg_permission FROM userconfig_default ORDER BY ucfg_id')->fetchAll(PDO::FETCH_NUM);

    // A 7.8.8 database: every optional reference holds 0, and the default settings are person-0 rows.
    $legacy = $useSchema($legacySchema);
    SQLUtils::sqlImport(dirname(__DIR__) . '/fixtures/Install-7.8.8.sql', $legacy);
    $legacy->exec("INSERT INTO family_fam (fam_ID, fam_Name, fam_DateEntered) VALUES (10, 'Rivera', NOW())");
    $legacy->exec("INSERT INTO person_per (per_ID, per_FirstName, per_fam_ID, per_DateEntered) VALUES (100, 'Single', 0, NOW()), (101, 'Member', 10, NOW())");
    $legacy->exec("INSERT INTO note_nte (nte_per_ID, nte_fam_ID, nte_Text, nte_DateEntered) VALUES (100, 0, 'Person note', NOW()), (0, 10, 'Family note', NOW())");
    $legacy->exec("INSERT INTO fundraiser_fr (fr_ID, fr_fund_ID, fr_title, fr_date, fr_EnteredDate) VALUES (1, 0, 'Auction', NOW(), NOW())");
    $legacy->exec("INSERT INTO donateditem_di (di_ID, di_item, di_FR_ID, di_donor_ID, di_buyer_ID, di_title, di_EnteredDate) VALUES (1, '1', 1, 0, 0, 'Quilt', NOW())");
    $legacy->exec('INSERT INTO paddlenum_pn (pn_ID, pn_fr_ID, pn_Num, pn_per_ID) VALUES (1, 1, 1, 0)');
    $legacy->exec("INSERT INTO events_event (event_id, event_type, event_title, event_start, event_end, location_id, primary_contact_person_id, secondary_contact_person_id) VALUES (100, 0, 'Open', NOW(), NOW(), 0, 0, 0)");
    $legacy->exec('UPDATE event_types SET type_grpid = 0');
    $legacy->exec('INSERT INTO kioskdevice_kdev (kdev_ID) VALUES (100)');
    $legacy->exec('INSERT INTO kioskassginment_kasm (kasm_kdevId, kasm_EventId) VALUES (100, 0)');
    $legacy->exec("UPDATE userconfig_ucfg SET ucfg_value = '1' WHERE ucfg_per_id = 0 AND ucfg_name = 'bAddEvent'");
    $personZeroRows = $legacy->query('SELECT ucfg_id, ucfg_name, ucfg_value, ucfg_permission FROM userconfig_ucfg WHERE ucfg_per_id = 0 ORDER BY ucfg_id')->fetchAll(PDO::FETCH_NUM);
    Assert::true(count($personZeroRows) > 1);
    $foreignKeys = static fn ($db): int => (int) $db->query("SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE()")->fetchColumn();
    $keysBefore = $foreignKeys($legacy);
    $types = static fn ($db): array => $db->query("SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME <> 'userconfig_default' ORDER BY TABLE_NAME, COLUMN_NAME")->fetchAll(PDO::FETCH_NUM);
    $typesBefore = $types($legacy);

    $upgrade();
    $upgraded = $shapes($legacy);
    foreach ($upgraded as $reference => $shape) {
        Assert::match('YES NULL %a%; zeros 0', $shape, $reference);
    }
    Assert::same($typesBefore, $types($legacy), 'Column types stay as they were');
    Assert::same([[100, null], [101, 10]], array_map(static fn (array $row): array => [(int) $row[0], $row[1] === null ? null : (int) $row[1]], $legacy->query('SELECT per_ID, per_fam_ID FROM person_per WHERE per_ID IN (100, 101) ORDER BY per_ID')->fetchAll(PDO::FETCH_NUM)));
    Assert::same([[100, null], [null, 10]], $legacy->query("SELECT nte_per_ID, nte_fam_ID FROM note_nte WHERE nte_Text IN ('Person note', 'Family note') ORDER BY nte_ID")->fetchAll(PDO::FETCH_NUM));
    Assert::same($personZeroRows, $defaults($legacy), 'The default settings, as the church set them, move to userconfig_default');
    Assert::same(0, (int) $legacy->query('SELECT COUNT(*) FROM userconfig_ucfg WHERE ucfg_per_id = 0')->fetchColumn());
    Assert::same($keysBefore, $foreignKeys($legacy), 'No foreign key is added');

    $upgrade();
    Assert::same($upgraded, $shapes($legacy), 'A second run changes nothing');
    Assert::same($personZeroRows, $defaults($legacy));

    // A fresh install already has this shape and its own defaults.
    $fresh = $useSchema($freshSchema);
    SQLUtils::sqlImport(APP_ROOT . '/mysql/install/Install.sql', $fresh);
    $installed = [$shapes($fresh), $defaults($fresh)];
    $upgrade();
    Assert::same($installed, [$shapes($fresh), $defaults($fresh)]);

    // Deleting a person removes their onboarding answers when no foreign key cascades.
    $fresh->exec('ALTER TABLE whycame_why DROP FOREIGN KEY fk_why_person');
    $fresh->exec("INSERT INTO person_per (per_ID, per_FirstName, per_LastName, per_DateEntered) VALUES (500, 'Visitor', 'Answers', NOW())");
    $fresh->exec("INSERT INTO whycame_why (why_per_ID, why_join, why_come, why_suggest, why_hearOfUs) VALUES (500, 'Friends', '', '', '')");
    PersonQuery::create()->findPk(500)->delete();
    Assert::same(0, WhyCameQuery::create()->filterByPerId(500)->count());
} finally {
    Propel::getServiceContainer()->closeConnections();
    $admin->exec("DROP DATABASE IF EXISTS `$legacySchema`");
    $admin->exec("DROP DATABASE IF EXISTS `$freshSchema`");
}
