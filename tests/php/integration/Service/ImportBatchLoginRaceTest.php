<?php

declare(strict_types=1);

use ChurchCRM\Authentication\AuthenticationProviders\IAuthenticationProvider;
use ChurchCRM\Authentication\AuthenticationResult;
use ChurchCRM\Authentication\Requests\AuthenticationRequest;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Exceptions\PersonDeletionBlockedException;
use ChurchCRM\model\ChurchCRM\User;
use ChurchCRM\Service\ImportBatchService;
use ChurchCRM\Service\UserService;
use ChurchCRM\Utils\SQLUtils;
use Propel\Runtime\Connection\ConnectionFactory;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;
use Tester\Assert;

require dirname(__DIR__, 2) . '/integration/bootstrap.php';

$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$schema = 'import_batch_login_race_test_' . bin2hex(random_bytes(6));
$first = null;
$second = null;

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

    $_SESSION['AuthenticationProvider'] = new class () implements IAuthenticationProvider {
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
            return (new User())->setPersonId(1)->setAdmin(true);
        }

        public function endSession(): void
        {
        }

        public function getPasswordChangeURL(): string
        {
            return '';
        }
    };

    $db->exec("INSERT INTO import_batch (id, source_file, created_at) VALUES (7, 'people.csv', NOW()), (8, 'more.csv', NOW()), (9, 'last.csv', NOW())");
    $db->exec("INSERT INTO family_fam (fam_ID, fam_Name, fam_DateEntered, import_batch_id) VALUES (40, 'Imported', NOW(), 7), (50, 'Later', NOW(), 8), (60, 'Last', NOW(), 9)");
    $db->exec("INSERT INTO person_per (per_ID, per_FirstName, per_LastName, per_fam_ID, per_DateEntered, import_batch_id) VALUES
        (41, 'Ira', 'Imported', 40, NOW(), 7), (42, 'Ann', 'Imported', 40, NOW(), 7),
        (51, 'Lee', 'Later', 50, NOW(), 8), (61, 'Cy', 'Last', 60, NOW(), 9), (62, 'Bo', 'Last', 60, NOW(), 9)");
    $db->exec("INSERT INTO user_usr (usr_per_ID, usr_UserName) VALUES (61, 'cy')");

    $first = Propel::getWriteConnection('default');
    $second = ConnectionFactory::create($config, $container->getAdapter('default'));
    // Without gap locks, only the person lock keeps a new login out of a removal's inventory.
    $first->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
    $second->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
    $second->exec('SET SESSION innodb_lock_wait_timeout = 1');
    // Each service opens its own transaction on Propel's write connection; this picks which session that is.
    $on = static function (ConnectionInterface $connection, callable $work) use ($manager): mixed {
        $manager->setConnection($connection);

        return $work();
    };

    $batches = new ImportBatchService();
    $users = new UserService();
    $perms = array_fill_keys(['addRecords', 'editRecords', 'deleteRecords', 'manageGroups', 'finance', 'manageFundraisers', 'manageMinistries', 'manageMyMinistries', 'notes', 'admin', 'addEvent'], 0);
    $review = static fn (int $batchId): array => $on($first, static fn (): array => $batches->verification($batchId));
    $remove = static fn (ConnectionInterface $connection, int $batchId, string $confirmation) => $on($connection, static fn () => $batches->remove($batchId, $confirmation));
    $createUser = static fn (ConnectionInterface $connection, int $personId, string $userName) => $on($connection, static fn () => $users->createUser($personId, $perms, $userName, false));
    $count = static fn (string $sql): int => (int) $db->query("SELECT COUNT(*) FROM $sql")->fetchColumn();
    $logins = static fn (array $review): array => array_column($review['attached']['logins'], 'userName');

    // Another request holds $lock, waits until this one is blocked on it, then runs $change and commits.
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

    $opened = $review(7);
    Assert::same([], $logins($opened));

    // A removal that waited on a login creation refuses the review opened before it; the refreshed review lists the login.
    $refusal = $race($lockPerson(41), "INSERT INTO user_usr (usr_per_ID, usr_UserName) VALUES (41, 'ira')", static fn () => $remove($first, 7, $opened['confirmation']));
    Assert::type(DomainException::class, $refusal);
    Assert::same('The records in this import batch changed. Review the updated counts before removing it.', $refusal->getMessage());
    Assert::same(['ira'], $logins($review(7)));

    // A login creation in flight holds its person against the removal. Once it commits, the review lists it
    // and its account note is history the removal refuses to delete.
    $first->beginTransaction();
    $createUser($first, 42, 'ann');
    Assert::exception(static fn () => $remove($second, 7, $review(7)['confirmation']), Throwable::class);
    $first->commit();
    $refreshed = $review(7);
    Assert::same(['ann', 'ira'], $logins($refreshed));
    Assert::exception(static fn () => $remove($first, 7, $refreshed['confirmation']), PersonDeletionBlockedException::class);
    Assert::same(1, $count('import_batch WHERE id = 7'));
    Assert::same(2, $count('user_usr WHERE usr_per_ID IN (41, 42)'));

    // A removal in flight holds its people against a login creation; then it deletes the login it listed.
    $listed = $review(9);
    Assert::same(['cy'], $logins($listed));
    $first->beginTransaction();
    $remove($first, 9, $listed['confirmation']);
    Assert::exception(static fn () => $createUser($second, 62, 'bo'), Throwable::class);
    $first->commit();
    Assert::same(0, $count('import_batch WHERE id = 9'));
    Assert::same(0, $count('user_usr WHERE usr_per_ID IN (61, 62)'));

    // A login creation that waited on a removal is refused once its person is gone, and stores nothing.
    $refusal = $race($lockPerson(51), 'DELETE FROM person_per WHERE per_ID = 51', static fn () => $createUser($first, 51, 'lee'));
    Assert::type(RuntimeException::class, $refusal);
    Assert::same('The selected person was not found.', $refusal->getMessage());
    Assert::same(0, $count('user_usr WHERE usr_per_ID = 51'));
    Assert::same(0, $count('userconfig_ucfg WHERE ucfg_per_id = 51'));
} finally {
    unset($_SESSION['AuthenticationProvider']);
    // An open transaction would hold the tables and stall the drop.
    $first?->forceRollBack();
    $second?->forceRollBack();
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
}
