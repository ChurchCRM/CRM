<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\DonatedItem;
use ChurchCRM\model\ChurchCRM\DonatedItemQuery;
use ChurchCRM\model\ChurchCRM\FundRaiserQuery;
use ChurchCRM\Service\FundRaiserService;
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
$schema = 'fundraiser_race_test_' . bin2hex(random_bytes(6));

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

    $first = Propel::getWriteConnection('default');
    $second = ConnectionFactory::create($config, $container->getAdapter('default'));
    $second->exec('SET SESSION innodb_lock_wait_timeout = 1');
    $first->exec('SET SESSION innodb_lock_wait_timeout = 1');

    $fundraiser = static function (int $id) use ($db): void {
        $db->exec("INSERT INTO fundraiser_fr (fr_ID, fr_title, fr_EnteredDate) VALUES ($id, 'Gala $id', '2026-01-01')");
    };
    $newItem = static fn (int $fundraiserId): DonatedItem => (new DonatedItem())
        ->setFrId($fundraiserId)->setItem('A1')->setTitle('Basket')->setEntereddate('2026-01-01');
    $items = static fn (int $id): int => (int) $db->query("SELECT COUNT(*) FROM donateditem_di WHERE di_FR_ID = $id")->fetchColumn();
    $exists = static fn (int $id): bool => (int) $db->query("SELECT COUNT(*) FROM fundraiser_fr WHERE fr_ID = $id")->fetchColumn() === 1;
    $service = new FundRaiserService();

    // An empty fundraiser is deleted; one with an item is refused and kept.
    $fundraiser(1);
    Assert::same(0, $service->deleteIfEmpty(1));
    Assert::false($exists(1));
    $fundraiser(2);
    $newItem(2)->save();
    Assert::same(1, $service->deleteIfEmpty(2));
    Assert::true($exists(2));

    // An item write refuses a fundraiser that is gone.
    Assert::exception(static fn () => $newItem(1)->save(), RuntimeException::class, 'Fundraiser not found');
    Assert::same(0, $items(1));

    // A save in flight holds the fundraiser: the overlapping delete waits, then sees the item.
    $fundraiser(3);
    $first->beginTransaction();
    $newItem(3)->save($first);
    Assert::exception(static fn () => $service->deleteIfEmpty(3, $second), Throwable::class);
    $first->commit();
    Assert::same(1, $service->deleteIfEmpty(3, $second));
    Assert::true($exists(3));
    Assert::same(1, $items(3));

    // A delete in flight holds the fundraiser: the overlapping save waits, then is refused.
    $fundraiser(4);
    $second->beginTransaction();
    Assert::same(0, $service->deleteIfEmpty(4, $second));
    Assert::exception(static fn () => $newItem(4)->save($first), Throwable::class);
    $second->commit();
    Assert::exception(static fn () => $newItem(4)->save($first), RuntimeException::class, 'Fundraiser not found');
    Assert::false($exists(4));
    Assert::same(0, $items(4));
} finally {
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
}
