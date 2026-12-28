<?php

declare(strict_types=1);

use ChurchCRM\Authentication\AuthenticationProviders\IAuthenticationProvider;
use ChurchCRM\Authentication\AuthenticationResult;
use ChurchCRM\Authentication\Requests\AuthenticationRequest;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Exceptions\PersonDeletionBlockedException;
use ChurchCRM\Exceptions\PersonMergeBlockedException;
use ChurchCRM\model\ChurchCRM\CanadianDonationReceipt;
use ChurchCRM\model\ChurchCRM\CanadianDonationReceiptEventQuery;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\model\ChurchCRM\User;
use ChurchCRM\Service\CanadianDonationReceiptService;
use ChurchCRM\Service\PersonDeletionService;
use ChurchCRM\Service\PersonMergeService;
use ChurchCRM\Utils\SQLUtils;
use ChurchCRM\Utils\TransactionConflict;
use Propel\Runtime\Connection\ConnectionFactory;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;
use Tester\Assert;

require dirname(__DIR__, 2) . '/integration/bootstrap.php';

$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$schema = 'canadian_receipt_actor_test_' . bin2hex(random_bytes(6));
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
        (20, 'Jordan', 'Keeper', NOW()), (21, 'Jordan', 'Keeper', NOW()), (22, 'Pat', 'Preparer', NOW()),
        (23, 'Eve', 'Actor', NOW()), (24, 'Ira', 'Issuer', NOW()), (25, 'Cam', 'Canceller', NOW()),
        (26, 'Rae', 'Reconciler', NOW()), (27, 'Casey', 'Clerk', NOW()), (28, 'Morgan', 'Counter', NOW())");
    $receipt = static fn (int $id, int $preparedBy, ?int $issuedBy, ?int $cancelledBy): string => sprintf(
        "(%d, '2023-%d', 2023, 'annual', 'register', '%s', 'Donor', '{}', 100, 100, '2024-01-15', 'ca-receipt-2', %d, NOW(), %s, %s)",
        $id, $id, $cancelledBy === null ? 'issued' : 'cancelled', $preparedBy, $issuedBy ?? 'NULL', $cancelledBy ?? 'NULL'
    );
    $db->exec('INSERT INTO canadian_receipt_cdr (cdr_ID, cdr_Serial, cdr_Year, cdr_Kind, cdr_Origin, cdr_State, cdr_DonorName, cdr_Snapshot, cdr_GrossCents, cdr_EligibleCents, cdr_IssueDate, cdr_TemplateVersion, cdr_PreparedBy, cdr_PreparedAt, cdr_IssuedBy, cdr_CancelledBy) VALUES '
        . implode(', ', [$receipt(1, 22, 1, null), $receipt(2, 1, 24, null), $receipt(3, 1, 1, 25), $receipt(4, 21, 21, null), $receipt(5, 1, 1, 21)]));
    $db->exec("INSERT INTO canadian_receipt_event_cdre (cdre_cdr_ID, cdre_Year, cdre_Date, cdre_ActorPerId, cdre_Action, cdre_Detail) VALUES
        (1, 2023, NOW(), 23, 'download', '[]'), (4, 2023, NOW(), 21, 'issue', '{\"serial\":\"2023-4\"}')");
    $db->exec("INSERT INTO canadian_receipt_year_cdry (cdry_Year, cdry_ReconciledBy, cdry_ReconciledAt) VALUES (2022, 26, NOW()), (2023, 21, NOW())");

    $exists = static fn (int $id): bool => PersonQuery::create()->filterById($id)->exists();
    $named = static fn (int $id): int => (int) $db->query("SELECT
        (SELECT COUNT(*) FROM canadian_receipt_cdr WHERE cdr_PreparedBy = $id) + (SELECT COUNT(*) FROM canadian_receipt_cdr WHERE cdr_IssuedBy = $id)
        + (SELECT COUNT(*) FROM canadian_receipt_cdr WHERE cdr_CancelledBy = $id) + (SELECT COUNT(*) FROM canadian_receipt_event_cdre WHERE cdre_ActorPerId = $id)
        + (SELECT COUNT(*) FROM canadian_receipt_year_cdry WHERE cdry_ReconciledBy = $id)")->fetchColumn();

    // A person the register names as who acted is kept, so the register still names them.
    foreach ([22, 23, 24, 25, 26] as $actorId) {
        Assert::exception(
            static fn () => PersonQuery::create()->findPk($actorId)->delete(),
            PersonDeletionBlockedException::class,
            '%A%financial history%A%'
        );
        Assert::true($exists($actorId));
    }

    // The merge plan counts the duplicate's register actions, and one recorded after the preview makes the confirmation stale.
    $merge = new PersonMergeService();
    $preview = static fn (): array => $merge->preview(PersonQuery::create()->findPk(20), PersonQuery::create()->findPk(21), 1);
    $receiptMoves = static fn (array $plan): array => array_values(array_filter($plan['moves'], static fn (array $move): bool => $move['label'] === 'Canadian receipt actions by the duplicate'));
    $stale = $preview();
    Assert::same([], $stale['blockers']);
    Assert::same([['label' => 'Canadian receipt actions by the duplicate', 'count' => 5]], $receiptMoves($stale));
    $db->exec("INSERT INTO canadian_receipt_event_cdre (cdre_cdr_ID, cdre_Year, cdre_Date, cdre_ActorPerId, cdre_Action, cdre_Detail) VALUES (5, 2023, NOW(), 21, 'cancel', '{\"serial\":\"2023-5\"}')");
    $plan = $preview();
    Assert::same([['label' => 'Canadian receipt actions by the duplicate', 'count' => 6]], $receiptMoves($plan));
    Assert::notSame($stale['planHash'], $plan['planHash']);
    Assert::exception(
        static fn () => $merge->merge(20, 21, [], true, $stale['planHash'], 1),
        PersonMergeBlockedException::class,
        'The two records changed since the confirmation was shown. Review the merge again.'
    );
    Assert::true($exists(21));

    // Merging moves every register action to the kept record and records the rewrite as a register event.
    Assert::same($receiptMoves($plan), $receiptMoves(['moves' => $merge->merge(20, 21, [], true, $plan['planHash'], 1)]));
    Assert::false($exists(21));
    Assert::same(0, $named(21));
    Assert::same(6, $named(20));
    $events = CanadianDonationReceiptEventQuery::create()->filterByAction('merge')->find();
    Assert::count(1, $events);
    Assert::same(1, (int) $events[0]->getActorPerId());
    Assert::null($events[0]->getReceiptId());
    Assert::same(['from' => 21, 'to' => 20, 'moved' => ['ReconciledBy' => 1, 'PreparedBy' => 1, 'IssuedBy' => 1, 'CancelledBy' => 1, 'ActorPerId' => 2]], json_decode((string) $events[0]->getDetail(), true));
    Assert::same('Person #21 was merged into person #20: 6 receipt actions now name the person kept.', CanadianDonationReceiptService::eventText($events[0]));

    // A receipt write runs as the signed-in person and is refused once that person is gone.
    $signIn = static function (int $personId): void {
        $_SESSION['AuthenticationProvider'] = new readonly class ($personId) implements IAuthenticationProvider {
            public function __construct(private int $personId)
            {
            }

            public function authenticate(AuthenticationRequest $AuthenticationRequest): AuthenticationResult
            {
                return new AuthenticationResult();
            }

            public function validateUserSessionIsActive(bool $updateLastOperationTimestamp): AuthenticationResult
            {
                return new AuthenticationResult();
            }

            public function getCurrentUser(): ?User
            {
                return (new User())->setPersonId($this->personId);
            }

            public function endSession(): void
            {
            }

            public function getPasswordChangeURL(): string
            {
                return '';
            }
        };
    };
    $signIn(999);
    Assert::exception(
        static fn () => CanadianDonationReceiptService::reconcileYear(2021, ''),
        UnexpectedValueException::class,
        'The person making this change no longer exists, so it was not saved. Sign in again.'
    );
    Assert::false(CanadianDonationReceiptService::isYearReconciled(2021));
    Assert::exception(static fn (): CanadianDonationReceipt => CanadianDonationReceiptService::cancel(1, 'Wrong donor', str_repeat('a', 32)), UnexpectedValueException::class, '%A%no longer exists%A%');
    Assert::same('issued', $db->query('SELECT cdr_State FROM canadian_receipt_cdr WHERE cdr_ID = 1')->fetchColumn());
    Assert::same(0, $named(999));

    $first = Propel::getWriteConnection('default');
    $second = ConnectionFactory::create($config, $container->getAdapter('default'));
    $first->exec('SET SESSION innodb_lock_wait_timeout = 1');
    $second->exec('SET SESSION innodb_lock_wait_timeout = 1');

    // A merge or deletion in flight holds the person: the receipt write waits, then is refused once the person is gone.
    $signIn(27);
    $second->beginTransaction();
    PersonDeletionService::lockPeople([27], $second);
    Assert::exception(static fn () => CanadianDonationReceiptService::reconcileYear(2021, ''), Throwable::class);
    $second->exec('DELETE FROM person_per WHERE per_ID = 27');
    $second->commit();
    Assert::exception(static fn () => CanadianDonationReceiptService::reconcileYear(2021, ''), UnexpectedValueException::class, '%A%no longer exists%A%');
    Assert::same(0, $named(27));

    // A receipt write in flight holds its actor, and a caller read before the deletion waited on it:
    // the guard never misses the write. MariaDB 10.x and MySQL return it; MariaDB 11.6.2+ (snapshot
    // isolation) ends the caller's transaction as a conflict instead.
    $signIn(28);
    $second->beginTransaction();
    $second->query('SELECT COUNT(*) FROM canadian_receipt_event_cdre')->fetchColumn();
    $first->beginTransaction();
    CanadianDonationReceiptService::reconcileYear(2021, '');
    $counter = PersonQuery::create()->findPk(28, $second);
    Assert::exception(static fn () => PersonDeletionService::assertCanDelete($counter, $second), Throwable::class);
    $first->commit();
    $refusal = Assert::exception(static fn () => PersonDeletionService::assertCanDelete($counter, $second), Throwable::class);
    Assert::true(
        TransactionConflict::is($refusal)
        || ($refusal instanceof PersonDeletionBlockedException && str_contains($refusal->getMessage(), 'financial history')),
        $refusal->getMessage()
    );
    $second->rollBack();
    Assert::true($exists(28));
    Assert::same(2, $named(28));

    // A receipt locks the family it names before its actor, as a merge or deletion does: held up by
    // a merge of its actor, it already holds the family, so the merge, which locked that family
    // first, could not have been waiting on it.
    $db->exec("INSERT INTO family_fam (fam_ID, fam_Name, fam_DateEntered) VALUES (30, 'Giver', NOW())");
    $imported = ['serial' => 'OLD-1', 'year' => 2021, 'familyId' => 30, 'kind' => 'annual', 'donorName' => 'Giver',
        'issueDate' => '2022-01-10', 'evidence' => 'Paper copy in the office safe', 'state' => 'active'];
    $second->beginTransaction();
    PersonDeletionService::lockPeople([28], $second);
    $first->beginTransaction();
    Assert::exception(static fn (): CanadianDonationReceipt => CanadianDonationReceiptService::import($imported, [], null, str_repeat('b', 32)), Throwable::class);
    Assert::exception(static fn () => PersonDeletionService::lockFamily(30, $second), Throwable::class);
    $first->rollBack();
    $second->rollBack();
} finally {
    unset($_SESSION['AuthenticationProvider']);
    // An open transaction would hold the tables and stall the drop.
    $first?->forceRollBack();
    $second?->forceRollBack();
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
}
