<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\UpgradeProgressRepository;
use ChurchCRM\Service\UpgradeService;
use ChurchCRM\Utils\SQLUtils;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;
use Tester\Assert;

require dirname(__DIR__) . '/bootstrap.php';

// Policy (George, Dec 26, 2026): foreign keys belong on new installs (Install.sql).
// Legacy upgrades only do safe things that never block on dirty data, so the
// blocking foreign-key and repair scripts were deregistered from upgrade.json.
// This test is the evidence for the two shapes that stranded churches:
//   1. a legacy database with dirty data (dangling fundraiser, note and
//      membership references, duplicate buyer numbers) upgrades through the
//      7.9.1 step without blocking and without its data being rewritten;
//   2. an install already stuck with a non-complete database_upgrade_progress
//      row for the fundraiser script (#14370) completes its upgrade through
//      the real UpgradeService, because the runner only looks up progress
//      rows for scripts still listed in upgrade.json, and the stuck rows are
//      left exactly as they were.

$removed = [
    '/mysql/upgrade/7.9.1-membership-note-foreign-keys-report.php',
    '/mysql/upgrade/7.9.1-membership-note-foreign-keys.sql',
    '/mysql/upgrade/7.9.1-fundraiser-foreign-keys.php',
    '/mysql/upgrade/7.9.1-paddle-number-unique.php',
    '/mysql/upgrade/7.9.3-event-foreign-keys.php',
    '/mysql/upgrade/7.9.3-people-foreign-keys-report.php',
    '/mysql/upgrade/7.9.3-people-foreign-keys.sql',
];

$manifest = json_decode(file_get_contents(APP_ROOT . '/mysql/upgrade.json'), true, 512, JSON_THROW_ON_ERROR);
foreach ($manifest as $step => $block) {
    foreach ($removed as $path) {
        Assert::false(in_array($path, $block['scripts'], true), "$path is deregistered from the $step step");
    }
}

// New installs keep every constraint: Install.sql is the enforcement surface.
$install = file_get_contents(APP_ROOT . '/mysql/install/Install.sql');
foreach (['fk_di_donor', 'fk_di_buyer', 'fk_fr_fund', 'fk_pn_fundraiser', 'fk_nte_person', 'fk_nte_family',
    'fk_p2g2r_person', 'fk_groupprop_master_group', 'fk_person_family', 'fk_eventcounts', 'paddlenum_pn_fr_num_uidx'] as $name) {
    Assert::true(str_contains($install, $name), "Install.sql still carries $name for new installs");
}

// The unshipped 7.9.3 scripts are deleted outright, and the cleanup PR that
// stacked on the rollback deleted the shipped 7.9.1 files as well: nothing of
// the blocking pattern is left in the tree to copy back into the chain.
foreach (['7.9.3-event-foreign-keys.php', '7.9.3-people-foreign-keys-report.php', '7.9.3-people-foreign-keys.sql'] as $file) {
    Assert::false(file_exists(APP_ROOT . '/mysql/upgrade/' . $file), "$file is deleted");
}
foreach (['7.9.1-membership-note-foreign-keys.sql', '7.9.1-membership-note-foreign-keys-report.php', '7.9.1-fundraiser-foreign-keys.php', '7.9.1-paddle-number-unique.php'] as $file) {
    Assert::false(file_exists(APP_ROOT . '/mysql/upgrade/' . $file), "$file is removed by the cleanup");
}

$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$schemas = ['walk' => 'blocking_rollback_' . bin2hex(random_bytes(6)), 'service' => 'blocking_rollback_svc_' . bin2hex(random_bytes(6))];
$tempRoot = null;

$seedDirty = static function (PDO $db): void {
    // Clean rows plus every dirty shape the removed scripts used to block or
    // rewrite: dangling fundraiser references, duplicate buyer numbers,
    // dangling note owners, memberships whose person or group is gone.
    $db->exec("INSERT INTO family_fam (fam_ID, fam_Name, fam_DateEntered) VALUES (10, 'Keys', NOW())");
    $db->exec("INSERT INTO person_per (per_ID, per_FirstName, per_Fam_ID, per_DateEntered) VALUES (20, 'Donor', 10, NOW()), (21, 'Buyer', 10, NOW())");
    $db->exec("INSERT INTO group_grp (grp_ID, grp_Name) VALUES (30, 'Choir')");
    $db->exec("INSERT INTO fundraiser_fr (fr_ID, fr_title, fr_EnteredDate, fr_fund_ID) VALUES (10, 'Auction', '2026-01-01', 1), (11, 'Empty', '2026-01-01', 0)");
    $db->exec("INSERT INTO donateditem_di (di_ID, di_item, di_FR_ID, di_title, di_donor_ID, di_buyer_ID, di_EnteredDate, di_sellprice)
        VALUES (30, 'A1', 10, 'Quilt', 20, 21, '2026-01-01', 80),
               (31, 'A2', 10, 'Unsold', 0, 0, '2026-01-01', 0),
               (32, 'A3', 10, 'Historical', 99, 98, '2026-01-01', 25)");
    $db->exec('INSERT INTO paddlenum_pn (pn_ID, pn_fr_ID, pn_Num, pn_per_ID) VALUES (40, 10, 1, 21), (41, 10, 2, 0), (42, 10, 1, 20)');
    $db->exec('INSERT INTO multibuy_mb (mb_ID, mb_per_ID, mb_item_ID, mb_count) VALUES (50, 21, 30, 3), (51, 98, 99, 2)');
    $db->exec('INSERT INTO person2group2role_p2g2r (p2g2r_per_ID, p2g2r_grp_ID, p2g2r_rle_ID) VALUES (20, 30, 1), (99, 30, 1), (20, 98, 1)');
    $db->exec("INSERT INTO note_nte (nte_ID, nte_per_ID, nte_fam_ID, nte_Text, nte_DateEntered, nte_Type) VALUES
        (1, 99, 0, 'Dangling person', NOW(), 'note'),
        (2, 0, 97, 'Dangling family', NOW(), 'note'),
        (3, 0, 0, 'No owner', NOW(), 'note')");
};
$pointPropelAt = static function (string $schema) use ($dsn, $user, $password): void {
    $container = Propel::getServiceContainer();
    $container->closeConnections();
    $container->setAdapterClass('default', 'mysql');
    $manager = new ConnectionManagerSingle('default');
    $manager->setConfiguration(['dsn' => $dsn . ';dbname=' . $schema, 'user' => $user, 'password' => $password]);
    $container->setConnectionManager($manager);
    $container->setDefaultDatasource('default');
    Propel::disableInstancePooling();
    require APP_ROOT . '/ChurchCRM/Config/PropelDatabaseMap.php';
};

try {
    $db = [];
    foreach ($schemas as $key => $schema) {
        $admin->exec("CREATE DATABASE `$schema` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $db[$key] = new PDO($dsn . ';dbname=' . $schema, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        SQLUtils::sqlImport(dirname(__DIR__) . '/fixtures/Install-7.8.8.sql', $db[$key]);
        $seedDirty($db[$key]);
    }

    // Case 1: walk the 7.9.1 step exactly as the runner does: for each script
    // the manifest lists, a non-complete progress row is a lockout, otherwise
    // start, run, mark complete. Nothing outside the list is read.
    $legacy = $db['walk'];
    $pointPropelAt($schemas['walk']);
    $connection = Propel::getConnection();
    $progress = new UpgradeProgressRepository($connection);
    $progress->ensureTable();
    $progress->start('7.9.1', '/mysql/upgrade/7.9.1-fundraiser-foreign-keys.php', '2026-12-23 06:51:29');
    $progress->start('7.9.1', '/mysql/upgrade/7.9.1-membership-note-foreign-keys.sql', '2026-12-23 06:51:30');

    $step = $manifest['pre-7.9.1'];
    Assert::same('7.9.1', $step['dbVersion']);
    foreach ($step['scripts'] as $script) {
        $row = $progress->find($step['dbVersion'], $script);
        Assert::null($row, "no stale progress row blocks $script");
        $progress->start($step['dbVersion'], $script, date('Y-m-d H:i:s'));
        $path = APP_ROOT . $script;
        if (pathinfo($path, PATHINFO_EXTENSION) === 'sql') {
            SQLUtils::sqlImport($path, $connection);
        } else {
            require $path;
        }
        $progress->setStatus($step['dbVersion'], $script, 'complete');
    }
    foreach ($step['scripts'] as $script) {
        Assert::same('complete', $progress->find($step['dbVersion'], $script)['status'], "$script completed");
    }
    Assert::same('started', $progress->find('7.9.1', '/mysql/upgrade/7.9.1-fundraiser-foreign-keys.php')['status']);
    Assert::same('started', $progress->find('7.9.1', '/mysql/upgrade/7.9.1-membership-note-foreign-keys.sql')['status']);

    // The dirty data is still there, byte for byte: a legacy upgrade must not
    // stall on it, renumber it, or quietly delete it. Repair is a product
    // decision for the finance tool (#14517), not an upgrade side effect.
    Assert::same(105.0, (float) $legacy->query('SELECT SUM(di_sellprice) FROM donateditem_di')->fetchColumn());
    Assert::same(3, (int) $legacy->query('SELECT COUNT(*) FROM donateditem_di')->fetchColumn());
    Assert::same(99, (int) $legacy->query('SELECT di_donor_ID FROM donateditem_di WHERE di_ID = 32')->fetchColumn());
    Assert::same(2, (int) $legacy->query('SELECT COUNT(*) FROM paddlenum_pn WHERE pn_fr_ID = 10 AND pn_Num = 1')->fetchColumn(), 'duplicate buyer numbers are not renumbered');
    Assert::same(3, (int) $legacy->query('SELECT COUNT(*) FROM note_nte')->fetchColumn());
    Assert::same(3, (int) $legacy->query('SELECT COUNT(*) FROM person2group2role_p2g2r')->fetchColumn());

    // And no constraint arrived through the back door: the legacy schema
    // gained no foreign keys and no buyer-number unique index from the walk.
    $constraints = (int) $legacy->query(
        "SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS
         WHERE CONSTRAINT_SCHEMA = DATABASE()
         AND TABLE_NAME IN ('fundraiser_fr', 'donateditem_di', 'paddlenum_pn', 'multibuy_mb', 'note_nte', 'person2group2role_p2g2r', 'groupprop_master')"
    )->fetchColumn();
    Assert::same(0, $constraints, 'legacy upgrade adds no foreign keys');
    $unique = (int) $legacy->query(
        "SELECT COUNT(*) FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'paddlenum_pn' AND INDEX_NAME = 'paddlenum_pn_fr_num_uidx'"
    )->fetchColumn();
    Assert::same(0, $unique, 'legacy upgrade adds no buyer-number unique index');

    // Case 2 (#14370): the same dirty data and the same stuck rows, this time
    // driven through the real UpgradeService against a manifest that carries
    // the real post-rollback 7.9.1 step. The service only ever looks up the
    // scripts the manifest lists, so the stuck rows cannot block it.
    $service = $db['service'];
    $service->exec('DELETE FROM version_ver');
    $service->exec("INSERT INTO version_ver (ver_version) VALUES ('7.9.0')");
    $tempRoot = sys_get_temp_dir() . '/crm-upgrade-rollback-' . bin2hex(random_bytes(6));
    mkdir($tempRoot . '/mysql', 0700, true);
    symlink(APP_ROOT . '/locale', $tempRoot . '/locale');
    symlink(APP_ROOT . '/vendor', $tempRoot . '/vendor');
    symlink(APP_ROOT . '/mysql/upgrade', $tempRoot . '/mysql/upgrade');
    file_put_contents($tempRoot . '/composer.json', '{"version":"7.9.1"}');
    file_put_contents($tempRoot . '/mysql/upgrade.json', json_encode([
        ['versions' => ['7.9.0'], 'scripts' => $step['scripts'], 'dbVersion' => '7.9.1'],
    ], JSON_THROW_ON_ERROR));
    SystemURLs::init('', [], APP_ROOT);
    SystemConfig::init();
    SystemURLs::init('', [], $tempRoot);
    $_SESSION = [];
    $pointPropelAt($schemas['service']);
    $serviceProgress = new UpgradeProgressRepository(Propel::getConnection());
    $serviceProgress->ensureTable();
    $serviceProgress->start('7.9.1', '/mysql/upgrade/7.9.1-fundraiser-foreign-keys.php', '2026-12-23 06:51:29');
    $serviceProgress->start('7.9.1', '/mysql/upgrade/7.9.1-membership-note-foreign-keys.sql', '2026-12-23 06:51:30');

    Assert::true(UpgradeService::upgradeDatabaseVersion(), 'upgrade completes despite the stuck rows');
    Assert::same('7.9.1', (string) $service->query('SELECT ver_version FROM version_ver ORDER BY ver_ID DESC LIMIT 1')->fetchColumn(), 'database version advances to 7.9.1');
    Assert::same('started', $serviceProgress->find('7.9.1', '/mysql/upgrade/7.9.1-fundraiser-foreign-keys.php')['status'], 'stuck fundraiser row is left unchanged');
    Assert::same('started', $serviceProgress->find('7.9.1', '/mysql/upgrade/7.9.1-membership-note-foreign-keys.sql')['status'], 'stuck notes row is left unchanged');
    foreach ($step['scripts'] as $script) {
        Assert::same('complete', $serviceProgress->find('7.9.1', $script)['status'], "$script completed through UpgradeService");
    }
    Assert::same(105.0, (float) $service->query('SELECT SUM(di_sellprice) FROM donateditem_di')->fetchColumn(), 'dirty data survives the service upgrade');
    Assert::same(99, (int) $service->query('SELECT di_donor_ID FROM donateditem_di WHERE di_ID = 32')->fetchColumn());
} finally {
    Propel::getServiceContainer()->closeConnections();
    foreach ($schemas as $schema) {
        $admin->exec("DROP DATABASE IF EXISTS `$schema`");
    }
    if ($tempRoot !== null) {
        unlink($tempRoot . '/locale');
        unlink($tempRoot . '/vendor');
        unlink($tempRoot . '/mysql/upgrade');
        unlink($tempRoot . '/mysql/upgrade.json');
        unlink($tempRoot . '/composer.json');
        rmdir($tempRoot . '/mysql');
        rmdir($tempRoot);
    }
}
