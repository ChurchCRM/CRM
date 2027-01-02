<?php

declare(strict_types=1);

use ChurchCRM\Authentication\AuthenticationProviders\IAuthenticationProvider;
use ChurchCRM\Authentication\AuthenticationResult;
use ChurchCRM\Authentication\Requests\AuthenticationRequest;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\User;
use ChurchCRM\Service\ImportBatchService;
use ChurchCRM\Utils\SQLUtils;
use Propel\Generator\Model\Datatype\ColumnType;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;
use Tester\Assert;

require dirname(__DIR__, 2) . '/integration/bootstrap.php';

$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$schema = 'import_batch_restore_test_' . bin2hex(random_bytes(6));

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
        public ?User $user = null;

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
            return $this->user;
        }

        public function endSession(): void
        {
        }

        public function getPasswordChangeURL(): string
        {
            return '';
        }
    };

    $_SESSION['AuthenticationProvider']->user = (new User())->setPersonId(1)->setAdmin(true);

    $db->exec("INSERT INTO person_custom_master (custom_Order, custom_Field, custom_Name, custom_FieldSec, type_ID) VALUES (1, 'c1', 'Shirt', 1, 3)");
    $db->exec('ALTER TABLE person_custom ADD c1 TEXT DEFAULT NULL');
    // The generated custom table map lists only the key.
    $container->getDatabaseMap('default')->getTable('person_custom')->addColumn('c1', 'C1', ColumnType::LONGVARCHAR);
    $db->exec("INSERT INTO import_batch (id, source_file, created_at) VALUES (7, 'people.csv', NOW())");
    $db->exec("INSERT INTO person_per (per_ID, per_FirstName, per_LastName, per_Email, per_City, per_DateEntered, per_guid) VALUES
        (61, 'Pat', 'Existing', 'old@example.org', 'Oldtown', NOW(), UUID()), (62, 'Sam', 'Existing', 'sam@example.org', 'Oldtown', NOW(), UUID())");
    $db->exec("INSERT INTO person_custom (per_ID, c1) VALUES (61, 'Blue'), (62, 'Green')");
    $db->exec("INSERT INTO property_pro (pro_ID, pro_Class, pro_prt_ID, pro_Name, pro_Description, pro_Prompt) VALUES (900, 'p', 1, 'Skill', 'Skill', 'Level')");
    $db->exec("INSERT INTO record2property_r2p (r2p_pro_ID, r2p_record_ID, r2p_Value) VALUES (900, 61, 'Low'), (900, 62, 'Low')");

    $connection = Propel::getWriteConnection('default');
    $simulateImport = static function (int $personId) use ($db, $connection): void {
        $before = $connection->transaction(static fn (): array => ImportBatchService::personState($personId, [900], $connection));
        $db->exec("UPDATE person_per SET per_City = 'Newtown', per_Email = 'new@example.org' WHERE per_ID = $personId");
        $db->exec("UPDATE person_custom SET c1 = 'Red' WHERE per_ID = $personId");
        $db->exec("UPDATE record2property_r2p SET r2p_Value = 'High' WHERE r2p_pro_ID = 900 AND r2p_record_ID = $personId");
        ImportBatchService::recordUpdate(7, $personId, $before, [900], $connection);
    };
    $simulateImport(61);
    $simulateImport(62);
    // Sam's city was edited after the import; that edit stays.
    $db->exec("UPDATE person_per SET per_City = 'Elsewhere' WHERE per_ID = 62");

    $empty = ImportBatchService::personState(61, [900], $connection);
    ImportBatchService::recordUpdate(7, 61, $empty, [900], $connection);
    Assert::same(2, (int) $db->query('SELECT COUNT(*) FROM import_batch_restore')->fetchColumn());

    $batches = new ImportBatchService();
    Assert::same(2, $batches->verification(7)['restorable']);
    Assert::false($batches->verification(7)['removable']);
    Assert::same([], $batches->remove(7, $batches->verification(7)['confirmation']));

    $row = static fn (int $id): array => $db->query("SELECT per_City, per_Email FROM person_per WHERE per_ID = $id")->fetch(PDO::FETCH_ASSOC);
    Assert::same(['per_City' => 'Oldtown', 'per_Email' => 'old@example.org'], $row(61));
    Assert::same('Green', $db->query('SELECT c1 FROM person_custom WHERE per_ID = 62')->fetchColumn());
    Assert::same('Blue', $db->query('SELECT c1 FROM person_custom WHERE per_ID = 61')->fetchColumn());
    Assert::same('Low', $db->query('SELECT r2p_Value FROM record2property_r2p WHERE r2p_record_ID = 61')->fetchColumn());
    Assert::same(['per_City' => 'Elsewhere', 'per_Email' => 'sam@example.org'], $row(62));
    Assert::same(0, (int) $db->query('SELECT COUNT(*) FROM import_batch_restore')->fetchColumn());

    // Changes 61 through an import of its own batch, runs what happened since, then removes that batch.
    $undo = static function (int $batchId, string $importSql, string $laterSql = '') use ($db, $connection, $batches): array {
        $db->exec("INSERT INTO import_batch (id, source_file, created_at) VALUES ($batchId, 'people.csv', NOW())");
        $before = ImportBatchService::personState(61, [], $connection);
        $db->exec($importSql);
        ImportBatchService::recordUpdate($batchId, 61, $before, [], $connection);
        if ($laterSql !== '') {
            $db->exec($laterSql);
        }

        return $batches->remove($batchId, $batches->verification($batchId)['confirmation']);
    };
    $value = static fn (string $column, string $table = 'person_per') => $db->query("SELECT $column FROM $table WHERE per_ID = 61")->fetchColumn();

    // An earlier address that is not valid stays replaced, and everything else still goes back.
    foreach (['per_Email', 'per_WorkEmail'] as $batchId => $column) {
        $db->exec("UPDATE person_per SET $column = 'n/a' WHERE per_ID = 61");
        Assert::same(
            ['Pat Existing: The earlier email address is not valid.'],
            $undo(10 + $batchId, "UPDATE person_per SET $column = 'fixed@example.org', per_City = 'Newtown' WHERE per_ID = 61"),
        );
        Assert::same(['fixed@example.org', 'Oldtown'], [$value($column), $value('per_City')]);
    }

    // Only the Owner may put back their own sign-in address.
    $db->exec('UPDATE user_usr SET usr_IsOwner = 0');
    $db->exec("INSERT INTO user_usr (usr_per_ID, usr_UserName, usr_Admin, usr_IsOwner) VALUES (61, 'pat.owner', 1, 1)");
    Assert::same(
        ["Pat Existing: Only the Owner can change the Owner's login."],
        $undo(12, "UPDATE person_per SET per_Email = 'owner@example.org' WHERE per_ID = 61"),
    );
    Assert::same('owner@example.org', $value('per_Email'));
    $db->exec('DELETE FROM user_usr WHERE usr_per_ID = 61');

    // An envelope number goes back only while nobody else holds it, and only for someone with Finance.
    SystemConfig::setValue('bUseDonationEnvelopes', '1');
    SystemConfig::setValue('bPersonEnvelopeNumbers', '1');
    $db->exec('UPDATE person_per SET per_Envelope = 10 WHERE per_ID = 61');
    $import = 'UPDATE person_per SET per_Envelope = 20 WHERE per_ID = 61';
    Assert::same(
        ['Pat Existing: The earlier envelope number is now assigned to someone else.'],
        $undo(13, $import, 'UPDATE person_per SET per_Envelope = 10 WHERE per_ID = 62'),
    );
    Assert::same(20, (int) $value('per_Envelope'));
    $db->exec('UPDATE person_per SET per_Envelope = IF(per_ID = 61, 10, NULL) WHERE per_ID IN (61, 62)');
    Assert::same([], $undo(14, $import));
    Assert::same(10, (int) $value('per_Envelope'));
    $session = $_SESSION['AuthenticationProvider'];
    $administrator = $session->user;
    $session->user = new class () extends User {
        public function isFinanceEnabled(): bool
        {
            return false;
        }
    };
    $session->user->setPersonId(1)->setAdmin(true);
    Assert::same(['Pat Existing: Only someone with Finance permission can change an envelope number.'], $undo(15, $import));
    $session->user = $administrator;

    // A new field that took the deleted field's column keeps its own value.
    Assert::same(
        ['Pat Existing: A custom field was changed or replaced after the import.'],
        $undo(16, "UPDATE person_custom SET c1 = 'Red' WHERE per_ID = 61", "UPDATE person_custom_master SET custom_Name = 'Allergy' WHERE custom_Field = 'c1'"),
    );
    Assert::same('Red', $value('c1', 'person_custom'));

    // A person with no custom values before the import has none after it is removed.
    $db->exec('DELETE FROM person_custom WHERE per_ID = 61');
    Assert::same([], $undo(17, "INSERT INTO person_custom (per_ID, c1) VALUES (61, 'Red')"));
    Assert::null($value('c1', 'person_custom'));

    // Nobody can change the values between the comparison and the write.
    $db->exec('SET SESSION innodb_lock_wait_timeout = 1');
    $connection->beginTransaction();
    ImportBatchService::personState(61, [900], $connection);
    foreach ([
        "UPDATE person_per SET per_City = 'Race' WHERE per_ID = 61",
        "UPDATE person_custom SET c1 = 'Race' WHERE per_ID = 61",
        "UPDATE record2property_r2p SET r2p_Value = 'Race' WHERE r2p_pro_ID = 900 AND r2p_record_ID = 61",
    ] as $edit) {
        Assert::exception(static fn () => $db->exec($edit), PDOException::class, '%a%Lock wait timeout%a%');
    }
    $connection->rollBack();
} finally {
    unset($_SESSION['AuthenticationProvider']);
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
}
