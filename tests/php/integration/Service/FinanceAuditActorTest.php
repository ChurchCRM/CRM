<?php

declare(strict_types=1);

use ChurchCRM\Authentication\AuthenticationProviders\LocalAuthentication;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Exceptions\PersonDeletionBlockedException;
use ChurchCRM\Exceptions\PersonMergeBlockedException;
use ChurchCRM\dto\PledgeGroupInput;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\model\ChurchCRM\TimelineEventQuery;
use ChurchCRM\Plugin\Hook\HookManager;
use ChurchCRM\Plugin\Hooks;
use ChurchCRM\Service\FinanceAuditService;
use ChurchCRM\Service\FinancialService;
use ChurchCRM\Service\GivingAttributionService;
use ChurchCRM\Service\PersonDeletionService;
use ChurchCRM\Service\PersonMergeService;
use ChurchCRM\Service\PledgeWriter;
use ChurchCRM\Utils\SQLUtils;
use ChurchCRM\Utils\TransactionConflict;
use ChurchCRM\Utils\VersionUtils;
use Propel\Runtime\Collection\ObjectCollection;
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
    $db->prepare('INSERT INTO version_ver (ver_version, ver_update_start, ver_update_end) VALUES (?, NOW(), NOW())')->execute([VersionUtils::getInstalledVersion()]);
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
        (23, 'Casey', 'Clerk', NOW()), (24, 'Morgan', 'Counter', NOW()), (25, 'Avery', 'Giver', NOW()),
        (50, 'Quinn', 'Counter', NOW()), (51, 'Jamie', 'Giver', NOW()), (52, 'Rowan', 'Clerk', NOW()), (53, 'Sage', 'Clerk', NOW())");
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

    // The merge event on the kept person is not restricted: the finance count stays in the preview only.
    $mergeNote = (string) TimelineEventQuery::create()->filterByPerId(20)->filterByType(PersonMergeService::NOTE_TYPE)->findOne()?->getText();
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

    // A write in flight holds its actor, and a caller read before the deletion waited on it: the
    // guard never misses the entry. MariaDB 10.x and MySQL return it; MariaDB 11.6.2+ (snapshot
    // isolation) ends the caller's transaction as a conflict instead.
    Assert::same(0, $entries(24));
    $second->beginTransaction();
    $second->query('SELECT COUNT(*) FROM finance_audit_faud')->fetchColumn();
    $first->beginTransaction();
    $closeDeposit(24);
    $counter = PersonQuery::create()->findPk(24, $second);
    Assert::exception(static fn () => PersonDeletionService::assertCanDelete($counter, $second), Throwable::class);
    $first->commit();
    $refusal = Assert::exception(static fn () => PersonDeletionService::assertCanDelete($counter, $second), Throwable::class);
    Assert::true(
        TransactionConflict::is($refusal)
        || ($refusal instanceof PersonDeletionBlockedException && str_contains($refusal->getMessage(), 'financial history')),
        $refusal->getMessage()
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
    Assert::exception(static fn (): string => (new PledgeWriter(25))->create($gift()), Throwable::class);
    Assert::exception(static fn () => PersonDeletionService::lockFamily(30, $second), Throwable::class);
    $first->rollBack();
    $second->rollBack();

    // Races a request against another process that holds $lock, waits until this connection is
    // blocked on it, then runs $change and commits. The request's own transaction reads before it
    // waits, so its snapshot predates the change: the MariaDB 11.6.2+ conflict, every time.
    $first->exec('SET SESSION innodb_lock_wait_timeout = 30');
    $race = static function (string $lock, string $change, Closure $request) use ($dsn, $schema, $user, $password): ?Throwable {
        $holder = <<<'PHP'
            [$dsn, $user, $password, $lock, $change] = json_decode($argv[1], true);
            $pdo = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $pdo->beginTransaction();
            $pdo->query($lock)->fetchAll();
            echo "locked\n";
            $deadline = microtime(true) + 30;
            // INNODB_TRX answers reads that come less than 0.1 s after the last one from a cached copy.
            do {
                usleep(200000);
                if (microtime(true) > $deadline) {
                    exit(2);
                }
            } while ((int) $pdo->query("SELECT COUNT(*) FROM information_schema.INNODB_TRX WHERE trx_state = 'LOCK WAIT'")->fetchColumn() === 0);
            $pdo->exec($change);
            $pdo->commit();
            PHP;
        $process = proc_open([PHP_BINARY, '-r', $holder, '--', json_encode([$dsn . ';dbname=' . $schema, $user, $password, $lock, $change])], [1 => ['pipe', 'w']], $pipes);
        Assert::same("locked\n", fgets($pipes[1]));
        $outcome = null;
        try {
            $request();
        } catch (Throwable $e) {
            $outcome = $e;
        }
        fclose($pipes[1]);
        Assert::same(0, proc_close($process), 'The request waited on the lock');

        return $outcome;
    };
    $lockPerson = static fn (int $id): string => "SELECT per_ID FROM person_per WHERE per_ID = $id FOR UPDATE";

    // A deletion waits on a finance write by the person, then refuses: the write's entry is history.
    $refusal = $race(
        $lockPerson(50),
        "INSERT INTO finance_audit_faud (faud_Date, faud_ActorPerId, faud_Action, faud_EntityType, faud_EntityId) VALUES (NOW(), 50, 'deposit.close', 'deposit', '6')",
        static fn () => PersonQuery::create()->findPk(50)->delete()
    );
    Assert::type(PersonDeletionBlockedException::class, $refusal);
    Assert::contains('financial history', $refusal->getMessage());
    Assert::true($exists(50));

    // A gift credited to a person waits on an edit of its acting person, then saves.
    $personGift = static fn (): PledgeGroupInput => PledgeGroupInput::fromPayload((object) [
        'type' => 'Payment', 'PersonID' => 51, 'Date' => date('Y-m-d'), 'FYID' => 29, 'iMethod' => 'CASH',
        'FundSplit' => [(object) ['FundID' => 1, 'Amount' => 10]],
    ]);
    Assert::null($race($lockPerson(52), "UPDATE person_per SET per_LastName = 'Clerk-Smith' WHERE per_ID = 52", static fn (): string => (new PledgeWriter(52))->create($personGift())));
    Assert::same(1, $entries(52));

    // Crediting an existing gift to a person waits on a deletion of its acting person, then is refused.
    $groupKey = (new PledgeWriter(22))->create($gift());
    $refusal = $race($lockPerson(53), 'DELETE FROM person_per WHERE per_ID = 53', static fn () => (new GivingAttributionService(53))->reattribute($groupKey, 51, null));
    Assert::type(UnexpectedValueException::class, $refusal);
    Assert::contains('no longer exists', $refusal->getMessage());
    Assert::same(0, $entries(53));

    // A write that waited on a lock decides on what committed while it waited, though it read
    // before the wait: a deposit closed, or a check number recorded, meanwhile refuses it.
    $first->exec('SET SESSION innodb_lock_wait_timeout = 10');
    $db->exec("INSERT INTO person_per (per_ID, per_FirstName, per_LastName, per_fam_ID, per_DateEntered) VALUES (26, 'Drew', 'Giver', 30, NOW())");
    $db->exec('INSERT INTO deposit_dep (dep_ID, dep_Date, dep_Closed) VALUES (5, CURDATE(), 0), (6, CURDATE(), 0), (7, CURDATE(), 0), (8, CURDATE(), 0), (9, CURDATE(), 0)');
    $byDrew = static fn (int $depositId, string $checkNo, float $amount = 10.0): object => (object) [
        'type' => 'Payment', 'PersonID' => 26, 'Date' => date('Y-m-d'), 'FYID' => 29, 'iMethod' => 'CHECK', 'iCheckNo' => $checkNo,
        'DepositID' => $depositId, 'FundSplit' => [(object) ['FundID' => 1, 'Amount' => $amount]],
    ];
    // Another request holds these rows, then commits after a pause, while this one runs $write.
    $whileHeld = static function (array $statements, callable $write) use ($dsn, $schema, $user, $password) {
        $code = '$db = new PDO(getenv("HELD_DSN"), getenv("HELD_USER"), getenv("HELD_PASSWORD"), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);'
            . '$db->beginTransaction();'
            . 'foreach (json_decode(getenv("HELD_SQL"), true) as $sql) { $st = $db->query($sql); if ($st->columnCount() > 0) { $st->fetchAll(); } }'
            . 'echo "held\n"; sleep(2); $db->commit();';
        $env = ['HELD_DSN' => $dsn . ';dbname=' . $schema, 'HELD_USER' => $user, 'HELD_PASSWORD' => $password, 'HELD_SQL' => json_encode($statements)];
        $process = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w']], $pipes, null, $env);
        try {
            Assert::same("held\n", fgets($pipes[1]));

            return $write();
        } finally {
            proc_close($process);
        }
    };
    $actorRow = 'SELECT per_ID FROM person_per WHERE per_ID = 25 FOR UPDATE';
    $close = static fn (int $depositId): string => "UPDATE deposit_dep SET dep_Closed = 1 WHERE dep_ID = $depositId";
    $writer = new PledgeWriter(25);
    $count = static fn (string $where): int => (int) $db->query("SELECT COUNT(*) FROM pledge_plg WHERE $where")->fetchColumn();

    Assert::exception(
        static fn () => $whileHeld([$actorRow, $close(5)], static fn () => $writer->create(PledgeGroupInput::fromPayload($byDrew(5, '601')))),
        DomainException::class,
        'Cannot add a payment to a closed deposit'
    );
    Assert::same(0, $count('plg_depID = 5'));

    $onSix = $writer->create(PledgeGroupInput::fromPayload($byDrew(6, '602')));
    Assert::exception(
        static fn () => $whileHeld([$actorRow, $close(6)], static fn () => $writer->replace($onSix, PledgeGroupInput::fromPayload($byDrew(6, '602', 12.0)))),
        DomainException::class,
        'Cannot edit a payment in a closed deposit'
    );
    Assert::same(0, $count("plg_GroupKey = '$onSix' AND plg_amount = 12"));

    $onEight = $writer->create(PledgeGroupInput::fromPayload($byDrew(8, '603')));
    Assert::exception(
        static fn () => $whileHeld([$actorRow, $close(7)], static fn () => $writer->replace($onEight, PledgeGroupInput::fromPayload($byDrew(7, '603')))),
        DomainException::class,
        'Cannot add a payment to a closed deposit'
    );
    Assert::same(0, $count('plg_depID = 7'));

    // The edit runs as the signed-in administrator (person 1); the other request records check 777 for the family.
    $session = (new ReflectionClass(LocalAuthentication::class))->newInstanceWithoutConstructor();
    $session->__unserialize(['currentUserId' => 1, 'authenticated' => true]);
    $_SESSION = ['AuthenticationProvider' => $session];
    $onNine = $writer->create(PledgeGroupInput::fromPayload($byDrew(9, '604')));
    $edit = $byDrew(9, '777');
    $edit->FundSplit = json_encode($edit->FundSplit);
    Assert::exception(
        static fn () => $whileHeld([
            'SELECT fam_ID FROM family_fam WHERE fam_ID = 30 FOR UPDATE',
            'SELECT per_ID FROM person_per WHERE per_ID = 1 FOR UPDATE',
            "INSERT INTO pledge_plg (plg_FamID, plg_FYID, plg_date, plg_amount, plg_PledgeOrPayment, plg_fundID, plg_method, plg_CheckNo, plg_depID, plg_NonDeductible, plg_GroupKey)
                VALUES (30, 29, CURDATE(), 5, 'Payment', 1, 'CHECK', '777', 9, 0, 'other-777')",
        ], static fn (): string => (new FinancialService())->updatePledgeOrPayment($edit, $onNine)),
        Exception::class,
        "Check number '777' for selected family already exists."
    );
    Assert::same(1, $count("plg_CheckNo = '777'"));

    // Removing a family's members locks them with the acting person in one ascending order: held
    // up by its actor (35), the removal holds the member below it (33) and not the one above (40).
    // Members read before the transaction that no longer match make it start over.
    $first->exec('SET SESSION innodb_lock_wait_timeout = 1');
    $db->exec("INSERT INTO family_fam (fam_ID, fam_Name, fam_DateEntered) VALUES (32, 'Leaving', NOW())");
    $db->exec("INSERT INTO person_per (per_ID, per_FirstName, per_LastName, per_fam_ID, per_DateEntered) VALUES
        (33, 'Lee', 'Leaving', 32, NOW()), (35, 'Sam', 'Admin', NULL, NOW()), (40, 'Kim', 'Leaving', 32, NOW())");
    $second->beginTransaction();
    PersonDeletionService::lockPeople([35], $second);
    $first->beginTransaction();
    Assert::exception(static fn (): ObjectCollection => PersonDeletionService::lockFamilyMembers(32, [33, 40], [35], $first), Throwable::class);
    PersonDeletionService::lockPeople([40], $second);
    $first->rollBack();
    $second->rollBack();
    $first->beginTransaction();
    Assert::same([33, 40], array_map(static fn ($member): int => (int) $member->getId(), iterator_to_array(PersonDeletionService::lockFamilyMembers(32, [33, 40], [35], $first), false)));
    Assert::exception(static fn (): ObjectCollection => PersonDeletionService::lockFamilyMembers(32, [33], [35], $first), UnexpectedValueException::class, "This family's members just changed. Try again.");
    $first->rollBack();

    // A write that loses a deadlock starts over and records once. Another process, made the heavier
    // transaction by its inserts, holds the acting person; once this write holds family 30 and waits
    // on that person, it asks for family 30, so the database ends this write as the deadlock victim.
    $first->exec('SET SESSION innodb_lock_wait_timeout = 30');
    $db->exec('CREATE TABLE deadlock_weight (id INT AUTO_INCREMENT PRIMARY KEY, v INT)');
    $db->exec("INSERT INTO donationfund_fun (fun_ID, fun_Active, fun_Name, fun_Order) VALUES (2, 'true', 'Missions', 2)");
    $deadlocked = static function (int $actorId, Closure $request) use ($dsn, $schema, $user, $password): mixed {
        $holder = <<<'PHP'
            [$dsn, $user, $password, $actorId] = json_decode($argv[1], true);
            $pdo = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $pdo->beginTransaction();
            $pdo->exec('INSERT INTO deadlock_weight (v) VALUES ' . implode(', ', array_fill(0, 500, '(1)')));
            $pdo->query("SELECT per_ID FROM person_per WHERE per_ID = $actorId FOR UPDATE")->fetchAll();
            echo "locked\n";
            $deadline = microtime(true) + 30;
            do {
                usleep(200000);
                if (microtime(true) > $deadline) {
                    exit(2);
                }
            } while ((int) $pdo->query("SELECT COUNT(*) FROM information_schema.INNODB_TRX WHERE trx_state = 'LOCK WAIT'")->fetchColumn() === 0);
            try {
                $pdo->query('SELECT fam_ID FROM family_fam WHERE fam_ID = 30 FOR UPDATE')->fetchAll();
            } catch (PDOException $e) {
                exit(3);
            }
            $pdo->commit();
            PHP;
        $process = proc_open([PHP_BINARY, '-r', $holder, '--', json_encode([$dsn . ';dbname=' . $schema, $user, $password, $actorId])], [1 => ['pipe', 'w']], $pipes);
        Assert::same("locked\n", fgets($pipes[1]));
        try {
            return $request();
        } finally {
            fclose($pipes[1]);
            Assert::same(0, proc_close($process), 'The write was the deadlock victim');
        }
    };
    $fired = [];
    $hooks = [];
    foreach ([Hooks::GIFT_RECORDED, Hooks::DONATION_RECEIVED] as $hook) {
        $hooks[$hook] = static function () use (&$fired, $hook): void {
            $fired[] = $hook;
        };
        HookManager::addAction($hook, $hooks[$hook]);
    }
    $group = static fn (string $key): array => $db->query("SELECT plg_fundID, plg_amount, plg_FamID FROM pledge_plg WHERE plg_GroupKey = '$key' ORDER BY plg_fundID")->fetchAll(PDO::FETCH_NUM);
    $logged = static fn (string $action, int $actorId): int => (int) $db->query("SELECT COUNT(*) FROM finance_audit_faud WHERE faud_Action = '$action' AND faud_ActorPerId = $actorId")->fetchColumn();
    $rowsBefore = $count('1 = 1');
    $createdBefore = $logged('payment.create', 22);
    $updatedBefore = $logged('payment.update', 1);

    $restarted = $deadlocked(22, static fn (): string => (new PledgeWriter(22))->create($gift()));
    Assert::equal([[1, '10.00', 30]], $group($restarted));
    Assert::same($rowsBefore + 1, $count('1 = 1'));
    Assert::same($createdBefore + 1, $logged('payment.create', 22));
    Assert::same([Hooks::DONATION_RECEIVED, Hooks::GIFT_RECORDED], $fired);

    // The signed-in administrator (person 1) edits the payment: 15 to the General Fund, 5 to a new fund.
    $fired = [];
    $edit = (object) [
        'type' => 'Payment', 'FamilyID' => 30, 'Date' => date('Y-m-d'), 'FYID' => 29, 'iMethod' => 'CASH',
        'FundSplit' => json_encode([['FundID' => 1, 'Amount' => 15], ['FundID' => 2, 'Amount' => 5]]),
    ];
    $deadlocked(1, static fn (): string => (new FinancialService())->updatePledgeOrPayment($edit, $restarted));
    Assert::equal([[1, '15.00', 30], [2, '5.00', 30]], $group($restarted));
    Assert::same($rowsBefore + 2, $count('1 = 1'));
    Assert::same($updatedBefore + 1, $logged('payment.update', 1));
    Assert::same([Hooks::DONATION_RECEIVED], $fired);
    foreach ($hooks as $hook => $callback) {
        HookManager::removeAction($hook, $callback);
    }
} finally {
    // An open transaction would hold the tables and stall the drop.
    $first?->forceRollBack();
    $second?->forceRollBack();
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
}
