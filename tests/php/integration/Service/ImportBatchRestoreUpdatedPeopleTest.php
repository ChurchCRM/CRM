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
    // The generated custom table map lists only the key.
    $container->getDatabaseMap('default')->getTable('person_custom')->addColumn('c1', 'C1', 'LONGVARCHAR');
    $db->exec("INSERT INTO import_batch (id, source_file, created_at) VALUES (7, 'people.csv', NOW())");
    $db->exec("INSERT INTO person_per (per_ID, per_FirstName, per_LastName, per_Email, per_City, per_DateEntered, per_guid) VALUES
        (61, 'Pat', 'Existing', 'old@example.org', 'Oldtown', NOW(), UUID()), (62, 'Sam', 'Existing', 'sam@example.org', 'Oldtown', NOW(), UUID())");
    $db->exec("INSERT INTO person_custom (per_ID, c1) VALUES (61, 'Blue'), (62, 'Green')");
    $db->exec("INSERT INTO property_pro (pro_ID, pro_Class, pro_prt_ID, pro_Name, pro_Description, pro_Prompt) VALUES (900, 'p', 1, 'Skill', 'Skill', 'Level')");
    $db->exec("INSERT INTO record2property_r2p (r2p_pro_ID, r2p_record_ID, r2p_Value) VALUES (900, 61, 'Low'), (900, 62, 'Low')");

    $connection = Propel::getWriteConnection('default');
    $simulateImport = static function (int $personId) use ($db, $connection): void {
        $before = ImportBatchService::personState($personId, $connection);
        $db->exec("UPDATE person_per SET per_City = 'Newtown', per_Email = 'new@example.org' WHERE per_ID = $personId");
        $db->exec("UPDATE person_custom SET c1 = 'Red' WHERE per_ID = $personId");
        $db->exec("UPDATE record2property_r2p SET r2p_Value = 'High' WHERE r2p_pro_ID = 900 AND r2p_record_ID = $personId");
        ImportBatchService::recordUpdate(7, $personId, $before, $connection);
    };
    $simulateImport(61);
    $simulateImport(62);
    // Sam's city was edited after the import; that edit stays.
    $db->exec("UPDATE person_per SET per_City = 'Elsewhere' WHERE per_ID = 62");

    $empty = ImportBatchService::personState(61, $connection);
    ImportBatchService::recordUpdate(7, 61, $empty, $connection);
    Assert::same(2, (int) $db->query('SELECT COUNT(*) FROM import_batch_restore')->fetchColumn());

    $batches = new ImportBatchService();
    $batches->remove(7, $batches->verification(7)['confirmation']);

    $row = static fn (int $id): array => $db->query("SELECT per_City, per_Email FROM person_per WHERE per_ID = $id")->fetch(PDO::FETCH_ASSOC);
    Assert::same(['per_City' => 'Oldtown', 'per_Email' => 'old@example.org'], $row(61));
    Assert::same('Green', $db->query('SELECT c1 FROM person_custom WHERE per_ID = 62')->fetchColumn());
    Assert::same('Blue', $db->query('SELECT c1 FROM person_custom WHERE per_ID = 61')->fetchColumn());
    Assert::same('Low', $db->query('SELECT r2p_Value FROM record2property_r2p WHERE r2p_record_ID = 61')->fetchColumn());
    Assert::same(['per_City' => 'Elsewhere', 'per_Email' => 'sam@example.org'], $row(62));
    Assert::same(0, (int) $db->query('SELECT COUNT(*) FROM import_batch_restore')->fetchColumn());
} finally {
    unset($_SESSION['AuthenticationProvider']);
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
}
