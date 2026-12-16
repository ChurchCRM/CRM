<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\FamilyRelationshipService;
use ChurchCRM\Utils\SQLUtils;
use Propel\Runtime\Connection\ConnectionFactory;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;
use Tester\Assert;

require dirname(__DIR__, 2) . '/integration/bootstrap.php';

$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$schema = 'family_rel_carry_' . bin2hex(random_bytes(6));

try {
    $admin->exec("CREATE DATABASE `$schema`");
    $db = new PDO($dsn . ';dbname=' . $schema, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    SQLUtils::sqlImport(APP_ROOT . '/mysql/install/Install.sql', $db);
    $config = ['dsn' => $dsn . ';dbname=' . $schema, 'user' => $user, 'password' => $password];
    $container = Propel::getServiceContainer();
    $container->closeConnections();
    $container->setAdapterClass('default', 'mysql');
    $manager = new ConnectionManagerSingle('default');
    $manager->setConfiguration($config);
    $container->setConnectionManager($manager);
    $container->setDefaultDatasource('default');
    Propel::disableInstancePooling();
    require APP_ROOT . '/ChurchCRM/Config/PropelDatabaseMap.php';
    SystemURLs::init('', ['http://localhost/'], APP_ROOT);
    SystemConfig::init();

    $db->exec("INSERT INTO family_fam (fam_ID, fam_Name, fam_DateEntered) VALUES (1, 'Kept', '2026-01-01 00:00:00'), (2, 'Duplicate', '2026-01-01 00:00:00'), (3, 'Other', '2026-01-01 00:00:00')");
    $db->exec("INSERT INTO family_relationship_famrel (famrel_fam_ID, famrel_related_fam_ID, famrel_type) VALUES (1, 3, 'sibling'), (2, 3, 'parent')");
    $duplicateLinkId = (int) $db->query('SELECT famrel_ID FROM family_relationship_famrel WHERE famrel_fam_ID = 2')->fetchColumn();

    $first = Propel::getWriteConnection('default');
    $second = ConnectionFactory::create($config, $container->getAdapter('default'));
    $first->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $first->beginTransaction();
    // Snapshot is fixed while the kept family still has its link.
    $first->query('SELECT famrel_ID FROM family_relationship_famrel')->fetchAll();
    $second->beginTransaction();
    $second->exec('DELETE FROM family_relationship_famrel WHERE famrel_fam_ID = 1 AND famrel_related_fam_ID = 3');
    $second->commit();
    // The snapshot still contains the link the other connection removed.
    Assert::same('2', (string) $first->query('SELECT COUNT(*) FROM family_relationship_famrel')->fetchColumn());

    $carried = (new FamilyRelationshipService())->carryLinks(2, 1, $first);
    $first->commit();

    $rows = $db->query('SELECT famrel_ID, famrel_fam_ID, famrel_related_fam_ID, famrel_type FROM family_relationship_famrel ORDER BY famrel_ID')->fetchAll(PDO::FETCH_ASSOC);
    Assert::same(1, $carried);
    Assert::same(1, count($rows));
    Assert::same('1', (string) $rows[0]['famrel_fam_ID']);
    Assert::same('3', (string) $rows[0]['famrel_related_fam_ID']);
    Assert::same('parent', $rows[0]['famrel_type']);
    Assert::notSame($duplicateLinkId, (int) $rows[0]['famrel_ID']);
    Assert::false((new FamilyRelationshipService())->unlink(3, $duplicateLinkId));
} finally {
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
}
