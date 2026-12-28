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
$schema = 'import_batch_blockers_test_' . bin2hex(random_bytes(6));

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

    $provider = new class () implements IAuthenticationProvider {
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

    $_SESSION['AuthenticationProvider'] = $provider;

    $db->exec("INSERT INTO import_batch (id, source_file, created_at) VALUES (7, 'people.csv', NOW())");
    $db->exec("INSERT INTO family_fam (fam_ID, fam_Name, fam_DateEntered, import_batch_id) VALUES (40, 'Imported', NOW(), 7)");
    $db->exec("INSERT INTO person_per (per_ID, per_FirstName, per_LastName, per_fam_ID, per_DateEntered, import_batch_id) VALUES (41, 'Ira', 'Imported', 40, NOW(), 7)");
    $db->exec("INSERT INTO donationfund_fun (fun_ID, fun_Name) VALUES (101, 'North'), (102, 'South')");
    // A later giving import for the same family, which has to be removed first.
    $db->exec("INSERT INTO import_batch (id, source_file, created_at) VALUES (8, 'giving.csv', NOW())");
    // One pledge split across two funds, and one event naming the same person as both contacts.
    $db->exec("INSERT INTO pledge_plg (plg_FamID, plg_date, plg_amount, plg_PledgeOrPayment, plg_fundID, plg_NonDeductible, plg_GroupKey) VALUES
        (40, '2026-12-27', 10, 'Pledge', 101, 0, 'split'), (40, '2026-12-27', 15, 'Pledge', 102, 0, 'split')");
    $db->exec("INSERT INTO events_event (event_id, event_title, event_type, event_desc, event_text, event_start, event_end, primary_contact_person_id, secondary_contact_person_id)
        VALUES (5, 'Picnic', 1, '', '', NOW(), NOW(), 41, 41)");

    $dependents = static fn (): array => (new ImportBatchService())->verification(7)['blockers']['batches'];
    $records = static function (): array {
        $found = [];
        foreach ((new ImportBatchService())->verification(7)['blockers']['records'] as $blocker) {
            $found[$blocker['label']] = $blocker;
        }

        return $found;
    };

    $db->exec("UPDATE pledge_plg SET import_batch_id = 8 WHERE plg_GroupKey = 'split'");
    Assert::count(1, $dependents());

    $found = $records();
    $pledges = $found['pledges for these families'];
    Assert::same(1, $pledges['total']);
    Assert::count(1, $pledges['items']);
    Assert::contains('25', $pledges['items'][0]['name']);
    Assert::contains('/finance/pledge/split', $pledges['items'][0]['url']);
    $events = $found['events that list these people as a contact'];
    Assert::same(1, $events['total']);
    Assert::count(1, $events['items']);

    // Without Finance access the page says that pledges block removal, and nothing about them.
    SystemConfig::setValue('bEnabledFinance', '0');
    Assert::same([], $dependents());
    $found = $records();
    $pledges = $found['pledges for these families'];
    Assert::same([], $pledges['items']);
    Assert::same(0, $pledges['total']);
    Assert::contains('Finance permission', $pledges['help']);
    Assert::count(1, $found['events that list these people as a contact']['items']);
} finally {
    unset($_SESSION['AuthenticationProvider']);
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
}
