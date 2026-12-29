<?php

declare(strict_types=1);

use ChurchCRM\Authentication\AuthenticationProviders\IAuthenticationProvider;
use ChurchCRM\Authentication\AuthenticationResult;
use ChurchCRM\Authentication\Requests\AuthenticationRequest;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\User;
use ChurchCRM\Service\CustomFieldService;
use ChurchCRM\Service\ImportBatchService;
use ChurchCRM\Utils\SQLUtils;
use Propel\Generator\Model\Datatype\ColumnType;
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
$schema = 'import_batch_custom_race_test_' . bin2hex(random_bytes(6));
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

    $db->exec("INSERT INTO person_custom_master (custom_Order, custom_Field, custom_Name, custom_FieldSec, type_ID) VALUES (1, 'c1', 'Shirt', 1, 3)");
    $db->exec('ALTER TABLE person_custom ADD c1 TEXT DEFAULT NULL');
    $db->exec("INSERT INTO family_custom_master (fam_custom_Order, fam_custom_Field, fam_custom_Name, fam_custom_FieldSec, type_ID) VALUES (1, 'c1', 'Parish', 1, 3)");
    $db->exec('ALTER TABLE family_custom ADD c1 TEXT DEFAULT NULL');
    // The generated custom table maps list only the key; Propel notices an update to an unmapped cN column.
    foreach (['person_custom', 'family_custom'] as $table) {
        $container->getDatabaseMap('default')->getTable($table)->addColumn('c1', 'C1', ColumnType::LONGVARCHAR);
    }
    $db->exec("INSERT INTO import_batch (id, source_file, created_at) VALUES (7, 'people.csv', NOW()), (8, 'more.csv', NOW())");
    $db->exec("INSERT INTO family_fam (fam_ID, fam_Name, fam_DateEntered, import_batch_id) VALUES (40, 'Imported', NOW(), 7), (50, 'Later', NOW(), 8)");
    $db->exec("INSERT INTO person_per (per_ID, per_FirstName, per_LastName, per_fam_ID, per_DateEntered, import_batch_id) VALUES
        (41, 'Ira', 'Imported', 40, NOW(), 7), (51, 'Lee', 'Later', 50, NOW(), 8)");

    $first = Propel::getWriteConnection('default');
    $second = ConnectionFactory::create($config, $container->getAdapter('default'));
    $second->exec('SET SESSION innodb_lock_wait_timeout = 1');
    // Each service opens its own transaction on Propel's write connection; this picks which session that is.
    $on = static function (ConnectionInterface $connection, callable $work) use ($manager): mixed {
        $manager->setConnection($connection);

        return $work();
    };

    $batches = new ImportBatchService();
    $customFields = new CustomFieldService();
    $review = static fn (int $batchId): array => $on($first, static fn (): array => $batches->verification($batchId));
    $remove = static fn (ConnectionInterface $connection, int $batchId, string $confirmation) => $on($connection, static fn () => $batches->remove($batchId, $confirmation));
    $savePerson = static fn (ConnectionInterface $connection, int $personId, string $value) => $on($connection, static fn () => $customFields->savePersonValues($personId, ['c1' => $value]));
    $saveFamily = static fn (ConnectionInterface $connection, int $familyId, string $value) => $on($connection, static fn () => $customFields->saveFamilyValues($familyId, ['c1' => $value]));
    $count = static fn (string $sql): int => (int) $db->query("SELECT COUNT(*) FROM $sql")->fetchColumn();
    $changed = 'The records in this import batch changed. Review the updated counts before removing it.';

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
    $lockFamily = static fn (int $id): string => "SELECT fam_ID FROM family_fam WHERE fam_ID = $id FOR UPDATE";

    $opened = $review(7);
    Assert::same(0, $opened['attached']['customValues']);

    // A removal that waited on a person save refuses the review opened before it; the refreshed review counts the value.
    $refusal = $race($lockPerson(41), "INSERT INTO person_custom (per_ID, c1) VALUES (41, 'Blue')", static fn () => $remove($first, 7, $opened['confirmation']));
    Assert::type(DomainException::class, $refusal);
    Assert::same($changed, $refusal->getMessage());
    $afterPerson = $review(7);
    Assert::same(1, $afterPerson['attached']['customValues']);

    // The same for a family save.
    $refusal = $race($lockFamily(40), "INSERT INTO family_custom (fam_ID, c1) VALUES (40, 'North')", static fn () => $remove($first, 7, $afterPerson['confirmation']));
    Assert::type(DomainException::class, $refusal);
    Assert::same($changed, $refusal->getMessage());
    $refreshed = $review(7);
    Assert::same(2, $refreshed['attached']['customValues']);

    // A save in flight holds its record against the removal.
    $first->beginTransaction();
    $savePerson($first, 41, 'Navy');
    Assert::exception(static fn () => $remove($second, 7, $refreshed['confirmation']), Throwable::class);
    $first->rollBack();
    $first->beginTransaction();
    $saveFamily($first, 40, 'South');
    Assert::exception(static fn () => $remove($second, 7, $refreshed['confirmation']), Throwable::class);
    $first->rollBack();

    // A removal in flight holds the person and the family against both saves; then it deletes the values it counted.
    $first->beginTransaction();
    $remove($first, 7, $refreshed['confirmation']);
    Assert::exception(static fn () => $savePerson($second, 41, 'Red'), Throwable::class);
    Assert::exception(static fn () => $saveFamily($second, 40, 'West'), Throwable::class);
    $first->commit();
    Assert::same(0, $count('import_batch WHERE id = 7'));
    Assert::same(0, $count('person_custom WHERE per_ID = 41'));
    Assert::same(0, $count('family_custom WHERE fam_ID = 40'));

    // A save that waited on a removal is refused once its record is gone, and stores nothing.
    $refusal = $race($lockPerson(51), 'DELETE FROM person_per WHERE per_ID = 51', static fn () => $savePerson($first, 51, 'Gold'));
    Assert::type(InvalidArgumentException::class, $refusal);
    Assert::same('That person no longer exists.', $refusal->getMessage());
    Assert::same(0, $count('person_custom WHERE per_ID = 51'));

    $refusal = $race($lockFamily(50), 'DELETE FROM family_fam WHERE fam_ID = 50', static fn () => $saveFamily($first, 50, 'East'));
    Assert::type(InvalidArgumentException::class, $refusal);
    Assert::same('That family no longer exists.', $refusal->getMessage());
    Assert::same(0, $count('family_custom WHERE fam_ID = 50'));
} finally {
    unset($_SESSION['AuthenticationProvider']);
    // An open transaction would hold the tables and stall the drop.
    $first?->forceRollBack();
    $second?->forceRollBack();
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
}
