<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Exceptions\PersonDeletionBlockedException;
use ChurchCRM\Exceptions\PersonMergeBlockedException;
use ChurchCRM\dto\PledgeGroupInput;
use ChurchCRM\model\ChurchCRM\NoteQuery;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\Service\FinanceAuditService;
use ChurchCRM\Service\PersonDeletionService;
use ChurchCRM\Service\PersonMergeService;
use ChurchCRM\Service\PledgeWriter;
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
$schema = 'finance_audit_actor_test_' . bin2hex(random_bytes(6));
$first = null;
$second = null;

try {
    $admin->exec("CREATE DATABASE `$schema`");
    $db = new PDO($dsn . ';dbname=' . $schema, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    SQLUtils::sqlImport(APP_ROOT . '/mysql/install/Install.sql', $db);
    $container = Propel::getServiceContainer();
    $container->closeConnections();
    $container->setAdapterClass('default', 'mysql');
    $config = ['dsn' => $dsn . ';dbname=' . $schema, 'user' => $user, 'password' => $password];
    $manager = new ConnectionManagerSingle('default');
    $manager->setConfiguration($config);
    $container->setConnectionManager($manager);
    $container->setDefaultDatasource('default');
    Propel::disableInstancePooling();
    require APP_ROOT . '/ChurchCRM/Config/PropelDatabaseMap.php';
    SystemURLs::init('', ['http://localhost/'], APP_ROOT);
    SystemConfig::init();

    $db->exec("INSERT INTO person_per (per_ID, per_FirstName, per_LastName, per_DateEntered) VALUES
        (20, 'Jordan', 'Keeper', NOW()), (21, 'Jordan', 'Keeper', NOW()), (22, 'Riley', 'Treasurer', NOW()),
        (23, 'Casey', 'Clerk', NOW()), (24, 'Morgan', 'Counter', NOW()), (25, 'Avery', 'Giver', NOW())");
    $db->exec("INSERT INTO family_fam (fam_ID, fam_Name, fam_DateEntered) VALUES (30, 'Giver', NOW())");

    $audit = new FinanceAuditService();
    $payment = [['id' => 1, 'type' => 'Payment', 'fundId' => 1, 'amount' => 25.0]];
    $audit->record('payment.create', FinanceAuditService::ENTITY_PLEDGE_GROUP, 'merged-actor', null, $payment, 21);
    $audit->record('payment.delete', FinanceAuditService::ENTITY_PLEDGE_GROUP, 'deleted-actor', $payment, null, 22);
    $actor = static fn (string $groupKey): array => $audit->history(FinanceAuditService::ENTITY_PLEDGE_GROUP, $groupKey)[0]['actor'];
    $exists = static fn (int $id): bool => PersonQuery::create()->filterById($id)->exists();
    $entries = static fn (int $actorId): int => (int) $db->query("SELECT COUNT(*) FROM finance_audit_faud WHERE faud_ActorPerId = $actorId")->fetchColumn();

    // The system (0) and system actors below 0 record without a person; a missing person is refused.
    $audit->record('deposit.close', FinanceAuditService::ENTITY_DEPOSIT, '1', ['closed' => false], ['closed' => true], 0);
    $audit->record('deposit.close', FinanceAuditService::ENTITY_DEPOSIT, '2', ['closed' => false], ['closed' => true], -1);
    Assert::same(1, $entries(0));
    Assert::same(1, $entries(-1));
    Assert::exception(
        static fn () => $audit->record('deposit.close', FinanceAuditService::ENTITY_DEPOSIT, '3', ['closed' => false], ['closed' => true], 999),
        UnexpectedValueException::class,
        'The person making this change no longer exists, so it was not saved. Sign in again.'
    );
    Assert::same(0, $entries(999));

    // A person who recorded a finance change is kept, so history still names them.
    Assert::exception(
        static fn () => PersonQuery::create()->findPk(22)->delete(),
        PersonDeletionBlockedException::class,
        '%A%financial history%A%'
    );
    Assert::true($exists(22));
    Assert::same(['id' => 22, 'name' => PersonQuery::create()->findPk(22)->getFullName()], $actor('deleted-actor'));

    // The merge plan counts the duplicate's entries, and one recorded after the preview makes the confirmation stale.
    $merge = new PersonMergeService();
    $preview = static fn (): array => $merge->preview(PersonQuery::create()->findPk(20), PersonQuery::create()->findPk(21), 1);
    $financeMoves = static fn (array $plan): array => array_values(array_filter($plan['moves'], static fn (array $move): bool => $move['label'] === 'Finance changes recorded by the duplicate'));
    $stale = $preview();
    Assert::same([], $stale['blockers']);
    Assert::same([['label' => 'Finance changes recorded by the duplicate', 'count' => 1]], $financeMoves($stale));
    $audit->record('payment.update', FinanceAuditService::ENTITY_PLEDGE_GROUP, 'merged-actor', $payment, $payment, 21);
    $plan = $preview();
    Assert::same([['label' => 'Finance changes recorded by the duplicate', 'count' => 2]], $financeMoves($plan));
    Assert::notSame($stale['planHash'], $plan['planHash']);
    Assert::exception(
        static fn () => $merge->merge(20, 21, [], true, $stale['planHash'], 1),
        PersonMergeBlockedException::class,
        'The two records changed since the confirmation was shown. Review the merge again.'
    );
    Assert::true($exists(21));

    // Merging a person who recorded a change names the kept record as who made it.
    Assert::same($financeMoves($plan), $financeMoves(['moves' => $merge->merge(20, 21, [], true, $plan['planHash'], 1)]));
    Assert::false($exists(21));
    Assert::same(['id' => 20, 'name' => PersonQuery::create()->findPk(20)->getFullName()], $actor('merged-actor'));

    // The merge note on the kept person is not private: the finance count stays in the preview only.
    $mergeNote = (string) NoteQuery::create()->filterByPerId(20)->filterByType(PersonMergeService::NOTE_TYPE)->findOne()?->getText();
    Assert::contains('merged the duplicate record', $mergeNote);
    Assert::notContains('Finance changes', $mergeNote);

    // The repoint is itself logged: who merged, the removed and kept ids, and how many entries moved.
    $repoint = $audit->history(FinanceAuditService::ENTITY_PERSON, '20');
    Assert::count(1, $repoint);
    Assert::same('actor.merge', $repoint[0]['action']);
    Assert::same(1, $repoint[0]['actor']['id']);
    Assert::same(['actorPersonId' => 21, 'entries' => 2], $repoint[0]['before']);
    Assert::same(['actorPersonId' => 20, 'entries' => 2], $repoint[0]['after']);
    Assert::same(0, $entries(21));

    $first = Propel::getWriteConnection('default');
    $second = ConnectionFactory::create($config, $container->getAdapter('default'));
    $first->exec('SET SESSION innodb_lock_wait_timeout = 1');
    $second->exec('SET SESSION innodb_lock_wait_timeout = 1');
    $closeDeposit = static fn (int $actorId) => $audit->record('deposit.close', FinanceAuditService::ENTITY_DEPOSIT, '4', ['closed' => false], ['closed' => true], $actorId, $first);

    // A merge or deletion in flight holds the person: the write waits, then is refused once the person is gone.
    $second->beginTransaction();
    PersonDeletionService::lockPeople([23], $second);
    Assert::exception(static fn () => $closeDeposit(23), Throwable::class);
    $second->exec('DELETE FROM person_per WHERE per_ID = 23');
    $second->commit();
    Assert::exception(static fn () => $closeDeposit(23), UnexpectedValueException::class, '%A%no longer exists%A%');
    Assert::same(0, $entries(23));

    // A write in flight holds its actor: the deletion waits, then sees the entry despite its earlier snapshot.
    Assert::same(0, $entries(24));
    $second->beginTransaction();
    $second->query('SELECT COUNT(*) FROM finance_audit_faud')->fetchColumn();
    $first->beginTransaction();
    $closeDeposit(24);
    $counter = PersonQuery::create()->findPk(24, $second);
    Assert::exception(static fn () => PersonDeletionService::assertCanDelete($counter, $second), Throwable::class);
    $first->commit();
    Assert::exception(
        static fn () => PersonDeletionService::assertCanDelete($counter, $second),
        PersonDeletionBlockedException::class,
        '%A%financial history%A%'
    );
    $second->rollBack();
    Assert::true($exists(24));

    // The actor lock is exclusive: a second write by the same person waits, so a write that also
    // credits that person as donor never has to upgrade a shared lock another write holds.
    $second->beginTransaction();
    FinanceAuditService::lockActor(25, $second);
    $first->beginTransaction();
    Assert::exception(static fn () => FinanceAuditService::lockActor(25, $first), Throwable::class);
    $first->rollBack();
    $second->rollBack();

    // A finance write locks the family it credits before the acting person, as a merge or deletion
    // does: held up by a merge of its actor, it already holds the family, so the merge, which locked
    // that family first, could not have been waiting on it.
    $gift = static fn (): PledgeGroupInput => PledgeGroupInput::fromPayload((object) [
        'type' => 'Payment', 'FamilyID' => 30, 'Date' => date('Y-m-d'), 'FYID' => 29, 'iMethod' => 'CASH',
        'FundSplit' => [(object) ['FundID' => 1, 'Amount' => 10]],
    ]);
    $second->beginTransaction();
    PersonDeletionService::lockPeople([25], $second);
    $first->beginTransaction();
    Assert::exception(static fn () => (new PledgeWriter(25))->create($gift()), Throwable::class);
    Assert::exception(static fn () => PersonDeletionService::lockFamily(30, $second), Throwable::class);
    $first->rollBack();
    $second->rollBack();
} finally {
    // An open transaction would hold the tables and stall the drop.
    $first?->forceRollBack();
    $second?->forceRollBack();
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
}
