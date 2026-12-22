<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Exceptions\PersonDeletionBlockedException;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\Service\FinanceAuditService;
use ChurchCRM\Service\PersonMergeService;
use ChurchCRM\Utils\SQLUtils;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;
use Tester\Assert;

require dirname(__DIR__, 2) . '/integration/bootstrap.php';

$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$schema = 'finance_audit_actor_test_' . bin2hex(random_bytes(6));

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
    SystemURLs::init('', ['http://localhost/'], APP_ROOT);
    SystemConfig::init();

    $db->exec("INSERT INTO person_per (per_ID, per_FirstName, per_LastName, per_DateEntered) VALUES
        (20, 'Jordan', 'Keeper', NOW()), (21, 'Jordan', 'Keeper', NOW()), (22, 'Riley', 'Treasurer', NOW())");

    $audit = new FinanceAuditService();
    $payment = [['id' => 1, 'type' => 'Payment', 'fundId' => 1, 'amount' => 25.0]];
    $audit->record('payment.create', FinanceAuditService::ENTITY_PLEDGE_GROUP, 'merged-actor', null, $payment, 21);
    $audit->record('payment.delete', FinanceAuditService::ENTITY_PLEDGE_GROUP, 'deleted-actor', $payment, null, 22);
    $actor = static fn (string $groupKey): array => $audit->history(FinanceAuditService::ENTITY_PLEDGE_GROUP, $groupKey)[0]['actor'];
    $exists = static fn (int $id): bool => PersonQuery::create()->filterById($id)->exists();

    // A person who recorded a finance change is kept, so history still names them.
    Assert::exception(
        static fn () => PersonQuery::create()->findPk(22)->delete(),
        PersonDeletionBlockedException::class,
        '%A%financial history%A%'
    );
    Assert::true($exists(22));
    Assert::same(['id' => 22, 'name' => PersonQuery::create()->findPk(22)->getFullName()], $actor('deleted-actor'));

    // Merging a person who recorded a change names the kept record as who made it.
    $merge = new PersonMergeService();
    $plan = $merge->preview(PersonQuery::create()->findPk(20), PersonQuery::create()->findPk(21), 1);
    Assert::same([], $plan['blockers']);
    $merge->merge(20, 21, [], true, $plan['planHash'], 1);
    Assert::false($exists(21));
    Assert::same(['id' => 20, 'name' => PersonQuery::create()->findPk(20)->getFullName()], $actor('merged-actor'));

    // The repoint is itself logged: who merged, the removed and kept ids, and how many entries moved.
    $repoint = $audit->history(FinanceAuditService::ENTITY_PERSON, '20');
    Assert::count(1, $repoint);
    Assert::same('actor.merge', $repoint[0]['action']);
    Assert::same(1, $repoint[0]['actor']['id']);
    Assert::same(['actorPersonId' => 21, 'entries' => 1], $repoint[0]['before']);
    Assert::same(['actorPersonId' => 20, 'entries' => 1], $repoint[0]['after']);
} finally {
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
}
