<?php

declare(strict_types=1);

use ChurchCRM\Service\UpgradeDataRepairRequiredException;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\SQLUtils;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;
use Tester\Assert;

require dirname(__DIR__) . '/bootstrap.php';

$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$legacySchema = 'event_fk_old_' . bin2hex(random_bytes(6));
$freshSchema = 'event_fk_new_' . bin2hex(random_bytes(6));
$admin->exec("CREATE DATABASE `$legacySchema` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$admin->exec("CREATE DATABASE `$freshSchema` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

try {
    $container = Propel::getServiceContainer();
    $manager = new ConnectionManagerSingle('default');
    $manager->setConfiguration(['dsn' => $dsn . ';dbname=' . $legacySchema . ';charset=utf8mb4', 'user' => $user, 'password' => $password]);
    $container->setAdapterClass('default', 'mysql');
    $container->setConnectionManager($manager);
    $container->setDefaultDatasource('default');
    SystemURLs::init('', [], APP_ROOT);

    $legacy = Propel::getWriteConnection('default');
    $fresh = new PDO($dsn . ';dbname=' . $freshSchema . ';charset=utf8mb4', $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    foreach ([$legacy, $fresh] as $db) {
        $db->exec("SET sql_mode=(SELECT REPLACE(REPLACE(@@sql_mode,'ONLY_FULL_GROUP_BY',''),'NO_ZERO_DATE',''))");
    }
    SQLUtils::sqlImport(dirname(__DIR__) . '/fixtures/Install-7.8.8.sql', $legacy);
    SQLUtils::sqlImport(APP_ROOT . '/mysql/install/Install.sql', $fresh);

    $upgradePath = '/mysql/upgrade/7.9.3-event-foreign-keys.php';
    $manifest = json_decode(file_get_contents(APP_ROOT . '/mysql/upgrade.json'), true, flags: JSON_THROW_ON_ERROR);
    Assert::contains($upgradePath, $manifest['current']['scripts']);
    Assert::contains('7.9.2', $manifest['current']['versions']);
    Assert::same('7.9.3', $manifest['current']['dbVersion']);
    $upgrade = static function () use ($upgradePath): void {
        require APP_ROOT . $upgradePath;
    };
    $constraints = static fn ($db): array => $db->query("SELECT k.TABLE_NAME, k.COLUMN_NAME, k.REFERENCED_TABLE_NAME, k.REFERENCED_COLUMN_NAME, r.DELETE_RULE
        FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r
        ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME AND r.TABLE_NAME = k.TABLE_NAME
        WHERE k.TABLE_SCHEMA = DATABASE() AND k.CONSTRAINT_NAME LIKE 'fk_%'
        AND k.TABLE_NAME IN ('event_attend','event_audience','calendar_events','events_event','event_types','kioskassginment_kasm','eventcountnames_evctnm','eventcounts_evtcnt')
        ORDER BY k.TABLE_NAME, k.COLUMN_NAME")->fetchAll(PDO::FETCH_ASSOC);

    $legacy->exec("INSERT INTO events_event (event_id,event_type,event_title,event_start,event_end,location_id,primary_contact_person_id,secondary_contact_person_id) VALUES
        (100,1,'Valid','2020-01-01 09:00:00','2020-01-01 10:00:00',0,1,0),
        (101,0,'Group only','2020-01-01 09:00:00','2020-01-01 10:00:00',0,0,0)");
    $legacy->exec('UPDATE event_types SET type_grpid = 0 WHERE type_id = 1');
    $legacy->exec('INSERT INTO kioskdevice_kdev (kdev_ID) VALUES (100)');
    $legacy->exec('INSERT INTO kioskassginment_kasm (kasm_kdevId,kasm_EventId) VALUES (100,0)');
    $legacy->exec('INSERT INTO event_attend (event_id,person_id) VALUES (100,1),(101,9999)');
    $legacy->exec("INSERT INTO group_grp (grp_ID,grp_Name) VALUES (100,'Audience')");
    $legacy->exec('INSERT INTO event_audience (event_id,group_id) VALUES (100,100),(100,9999),(9999,100),(9999,9999)');
    $legacy->exec("INSERT INTO eventcounts_evtcnt (evtcnt_eventid,evtcnt_countid,evtcnt_countname,evtcnt_countcount) VALUES (100,9999,'Removed definition',42)");
    $before = $constraints($legacy);
    Assert::exception($upgrade, UpgradeDataRepairRequiredException::class, '%a%load any ChurchCRM page: the upgrade checks again.%a%event_attend.person_id%a%9999%a%');
    Assert::same($before, $constraints($legacy), 'Audit blocks before any FK is installed');
    Assert::same(2, (int) $legacy->query('SELECT COUNT(*) FROM event_attend')->fetchColumn());
    Assert::same([[100, 100], [100, 9999], [9999, 100], [9999, 9999]], $legacy->query('SELECT event_id,group_id FROM event_audience ORDER BY event_id,group_id')->fetchAll(PDO::FETCH_NUM), 'A refusal keeps audience links an administrator may be restoring');
    Assert::same(0, (int) $legacy->query('SELECT location_id FROM events_event WHERE event_id=100')->fetchColumn());

    // Restore the missing parent, as an administrator would after reviewing the audit.
    $legacy->exec("INSERT INTO person_per (per_ID,per_DateEntered) VALUES (9999,NOW())");
    $upgrade();
    Assert::count(15, $constraints($legacy));
    Assert::same($constraints($fresh), $constraints($legacy));
    $upgrade();
    Assert::same($constraints($fresh), $constraints($legacy));
    Assert::same([[100, 100]], $legacy->query('SELECT event_id,group_id FROM event_audience')->fetchAll(PDO::FETCH_NUM));
    // Resume a partially applied upgrade whose supporting index already exists.
    $legacy->exec('ALTER TABLE calendar_events DROP FOREIGN KEY fk_calendar_events_event_id');
    $upgrade();
    Assert::same($constraints($fresh), $constraints($legacy));
    Assert::same([null, null, null, null], array_values($legacy->query('SELECT event_type,location_id,primary_contact_person_id,secondary_contact_person_id FROM events_event WHERE event_id=101')->fetch(PDO::FETCH_ASSOC)));
    Assert::null($legacy->query('SELECT type_grpid FROM event_types WHERE type_id=1')->fetchColumn());
    Assert::null($legacy->query('SELECT kasm_EventId FROM kioskassginment_kasm WHERE kasm_kdevId=100')->fetchColumn());
    Assert::same(42, (int) $legacy->query('SELECT evtcnt_countcount FROM eventcounts_evtcnt WHERE evtcnt_eventid=100 AND evtcnt_countid=9999')->fetchColumn());

    foreach ([$legacy, $fresh] as $db) {
        $db->exec("INSERT INTO person_per (per_ID, per_DateEntered) VALUES (10000,NOW()),(10001,NOW())");
        $db->exec("INSERT INTO group_grp (grp_ID,grp_Name) VALUES (10000,'Group')");
        $db->exec("INSERT INTO calendars (calendar_id,name) VALUES (10000,'Calendar')");
        $db->exec("INSERT INTO locations (location_id,location_typeId,location_name,location_address,location_city,location_state,location_zip,location_country) VALUES (10000,1,'Place','','','','','')");
        $db->exec("INSERT INTO event_types (type_id,type_name,type_grpid) VALUES (10000,'Type',10000)");
        $db->exec("INSERT INTO events_event (event_id,event_type,event_start,event_end,location_id,primary_contact_person_id,secondary_contact_person_id) VALUES (10000,10000,NOW(),NOW(),10000,10000,10000)");
        $db->exec('INSERT INTO event_attend (event_id,person_id) VALUES (10000,10001)');
        $db->exec('INSERT INTO event_audience (event_id,group_id) VALUES (10000,10000)');
        $db->exec('INSERT INTO calendar_events (event_id,calendar_id) VALUES (10000,10000)');
        $db->exec("INSERT INTO eventcountnames_evctnm (evctnm_countid,evctnm_eventtypeid,evctnm_countname) VALUES (10000,10000,'Count')");
        $db->exec("INSERT INTO eventcounts_evtcnt (evtcnt_eventid,evtcnt_countid,evtcnt_countname,evtcnt_countcount) VALUES (10000,10000,'Count',5)");
        $db->exec('INSERT INTO kioskdevice_kdev (kdev_ID) VALUES (10000)');
        $db->exec('INSERT INTO kioskassginment_kasm (kasm_kdevId,kasm_EventId) VALUES (10000,10000)');

        foreach ([
            'INSERT INTO event_attend (event_id,person_id) VALUES (10000,99999)',
            'INSERT INTO event_attend (event_id,person_id) VALUES (99999,10001)',
            'UPDATE event_audience SET group_id=99999 WHERE event_id=10000',
            'UPDATE event_audience SET event_id=99999 WHERE event_id=10000',
            'UPDATE calendar_events SET calendar_id=99999 WHERE event_id=10000',
            'UPDATE calendar_events SET event_id=99999 WHERE event_id=10000',
            'UPDATE events_event SET event_type=99999 WHERE event_id=10000',
            'UPDATE events_event SET location_id=99999 WHERE event_id=10000',
            'UPDATE events_event SET primary_contact_person_id=99999 WHERE event_id=10000',
            'UPDATE events_event SET secondary_contact_person_id=99999 WHERE event_id=10000',
            'UPDATE event_types SET type_grpid=99999 WHERE type_id=10000',
            'UPDATE kioskassginment_kasm SET kasm_EventId=99999 WHERE kasm_kdevId=10000',
            'UPDATE kioskassginment_kasm SET kasm_kdevId=99999 WHERE kasm_kdevId=10000',
            'UPDATE eventcountnames_evctnm SET evctnm_eventtypeid=99999 WHERE evctnm_countid=10000',
            'UPDATE eventcounts_evtcnt SET evtcnt_eventid=99999 WHERE evtcnt_eventid=10000',
            'DELETE FROM person_per WHERE per_ID=10001',
            'DELETE FROM locations WHERE location_id=10000',
            'DELETE FROM event_types WHERE type_id=10000',
            'DELETE FROM events_event WHERE event_id=10000',
        ] as $sql) {
            Assert::exception(static fn () => $db->exec($sql), PDOException::class, '%a%foreign key constraint%a%');
        }
        Assert::same(1, (int) $db->query('SELECT COUNT(*) FROM event_attend WHERE event_id=10000 AND person_id=10001')->fetchColumn());
        $db->exec('DELETE FROM person_per WHERE per_ID=10000');
        Assert::same([null, null], $db->query('SELECT primary_contact_person_id,secondary_contact_person_id FROM events_event WHERE event_id=10000')->fetch(PDO::FETCH_NUM));
        $db->exec('DELETE FROM group_grp WHERE grp_ID=10000');
        Assert::null($db->query('SELECT type_grpid FROM event_types WHERE type_id=10000')->fetchColumn());
        Assert::same(0, (int) $db->query('SELECT COUNT(*) FROM event_audience WHERE event_id=10000')->fetchColumn());
        $db->exec('DELETE FROM calendars WHERE calendar_id=10000');
        Assert::same(0, (int) $db->query('SELECT COUNT(*) FROM calendar_events WHERE event_id=10000')->fetchColumn());
        $db->exec('DELETE FROM eventcountnames_evctnm WHERE evctnm_countid=10000');
        Assert::same(5, (int) $db->query('SELECT evtcnt_countcount FROM eventcounts_evtcnt WHERE evtcnt_eventid=10000')->fetchColumn());
        $db->exec('DELETE FROM kioskdevice_kdev WHERE kdev_ID=10000');
        Assert::same(0, (int) $db->query('SELECT COUNT(*) FROM kioskassginment_kasm WHERE kasm_kdevId=10000')->fetchColumn());
        $db->exec('DELETE FROM events_event WHERE event_id=10000');
        Assert::same(0, (int) $db->query('SELECT COUNT(*) FROM event_attend WHERE event_id=10000')->fetchColumn());
        Assert::same(0, (int) $db->query('SELECT COUNT(*) FROM eventcounts_evtcnt WHERE evtcnt_eventid=10000')->fetchColumn());
    }
} finally {
    $admin->exec("DROP DATABASE `$legacySchema`");
    $admin->exec("DROP DATABASE `$freshSchema`");
}
