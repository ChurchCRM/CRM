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
            return $this->user ??= (new User())->setPersonId(1)->setAdmin(true);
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

    // Events, event types and fundraisers follow their own module and permission gates.
    $db->exec("INSERT INTO import_batch (id, source_file, created_at) VALUES (9, 'groups.csv', NOW())");
    $db->exec("INSERT INTO group_grp (grp_ID, grp_Name, import_batch_id) VALUES (60, 'Choir', 9)");
    $db->exec("INSERT INTO event_types (type_id, type_name, type_grpid) VALUES (70, 'Rehearsal', 60)");
    $db->exec("INSERT INTO event_audience (event_id, group_id) VALUES (5, 60)");
    $db->exec("INSERT INTO volunteer_ministry_vmin (vmin_ID, vmin_Name, vmin_CreatedDate) VALUES (80, 'Music', NOW())");
    $db->exec("INSERT INTO volunteer_team_vtem (vtem_ID, vtem_vmin_ID, vtem_Name, vtem_grp_ID) VALUES (90, 80, 'Singers', 60)");

    $db->exec("INSERT INTO list_lst (lst_ID, lst_OptionID, lst_OptionName, import_batch_id) VALUES (130, 1, 'Alto', 9)");
    $db->exec("INSERT INTO group_grp (grp_ID, grp_Name, grp_RoleListID) VALUES (61, 'Ushers', 130)");

    $db->exec("INSERT INTO import_batch (id, source_file, created_at) VALUES (10, 'later-groups.csv', NOW())");
    $db->exec("UPDATE group_grp SET import_batch_id = 10 WHERE grp_ID = 61");

    $groups = static function (): array {
        $found = [];
        foreach ((new ImportBatchService())->verification(9)['blockers']['records'] as $blocker) {
            $found[$blocker['label']] = $blocker;
        }

        return $found;
    };
    $assertHidden = static function (array $blocker, string $help): void {
        Assert::same([], $blocker['items']);
        Assert::same(0, $blocker['total']);
        Assert::contains($help, $blocker['help']);
    };

    SystemConfig::setValue('bEnabledEvents', '1');
    $found = $groups();
    Assert::count(1, $found['event audiences for these groups']['items']);
    Assert::count(1, $found['event types linked to these groups']['items']);
    Assert::count(1, $found['volunteer teams for these groups']['items']);
    Assert::count(1, $found['groups that use these roles']['items']);
    Assert::count(1, (new ImportBatchService())->verification(9)['blockers']['batches']);

    // The list stops at 50 records and still reports how many there are.
    foreach (range(100, 150) as $eventId) {
        $db->exec("INSERT INTO events_event (event_id, event_title, event_type, event_desc, event_text, event_start, event_end) VALUES ($eventId, 'Practice $eventId', 1, '', '', NOW(), NOW())");
        $db->exec("INSERT INTO event_audience (event_id, group_id) VALUES ($eventId, 60)");
    }
    $audiences = $groups()['event audiences for these groups'];
    Assert::count(50, $audiences['items']);
    Assert::same(52, $audiences['total']);


    SystemConfig::setValue('bEnabledEvents', '0');
    $found = $groups();
    $assertHidden($found['event audiences for these groups'], 'access to Events');
    $assertHidden($found['event types linked to these groups'], 'Add Event permission');
    $assertHidden($records()['events that list these people as a contact'], 'access to Events');

    // Someone without Ministries access learns that a team blocks removal, and nothing about it.
    $provider->user = (new User())->setPersonId(2)->setAdmin(false);
    $found = $groups();
    $assertHidden($found['volunteer teams for these groups'], 'access to these ministries');
    $assertHidden($found['groups that use these roles'], 'Manage Groups permission');
    // Nor which import holds that group.
    Assert::same([], (new ImportBatchService())->verification(9)['blockers']['batches']);

    // Two queued emails with the same subject for one person, and one being sent to the family.
    $db->exec("INSERT INTO email_log_eml (eml_ID, eml_per_ID, eml_fam_ID, eml_Address, eml_Kind, eml_Subject, eml_Status, eml_DateSent) VALUES
        (501, 41, NULL, 'ira@example.test', 'composer', 'Welcome', 'queued', '2026-12-28 10:00:00'),
        (502, 41, NULL, 'ira@example.test', 'composer', 'Welcome', 'queued', '2026-12-28 10:00:00'),
        (503, NULL, 40, 'imported@example.test', 'composer', 'Newsletter', 'sending', '2026-12-28 11:00:00'),
        (504, 41, NULL, 'ira@example.test', 'composer', 'Already sent', 'sent', '2026-12-27 10:00:00')");
    $provider->user = (new User())->setPersonId(1)->setAdmin(true);
    $found = $records();
    $personMail = $found['queued emails for these people'];
    Assert::same(2, $personMail['total']);
    Assert::count(2, $personMail['items']);
    $urls = array_column($personMail['items'], 'url');
    sort($urls);
    Assert::same(['/admin/email/log?id=501', '/admin/email/log?id=502'], $urls);
    $names = array_column($personMail['items'], 'name');
    Assert::notSame($names[0], $names[1]);
    foreach ($names as $name) {
        Assert::contains('Ira Imported', $name);
        Assert::contains('Welcome', $name);
        Assert::contains('Queued', $name);
    }
    Assert::contains('waiting to be sent', $personMail['help']);
    $familyMail = $found['queued emails for these families'];
    Assert::same(1, $familyMail['total']);
    Assert::same('/admin/email/log?id=503', $familyMail['items'][0]['url']);
    Assert::contains('Sending', $familyMail['items'][0]['name']);

    // Someone who may not read the email log still sees the blockers, linked to the profile.
    $db->exec("UPDATE config_cfg SET cfg_value = 'roles-only' WHERE cfg_name = 'sAuthorizationMode'");
    SystemConfig::init();
    $provider->user = (new User())->setPersonId(2)->setAdmin(false);
    Assert::false($provider->user->canReadCommunicationLog());
    $found = $records();
    $personMail = $found['queued emails for these people'];
    Assert::count(2, $personMail['items']);
    foreach (array_column($personMail['items'], 'url') as $url) {
        Assert::contains('/people/view/41', $url);
    }
    Assert::contains('/people/family/40', $found['queued emails for these families']['items'][0]['url']);
    Assert::contains('waiting to be sent', $personMail['help']);
    $db->exec("UPDATE config_cfg SET cfg_value = 'roles-with-legacy' WHERE cfg_name = 'sAuthorizationMode'");
    SystemConfig::init();
    $provider->user = (new User())->setPersonId(1)->setAdmin(true);

    // If the details cannot be loaded, each kind of blocker is still listed.
    $provider->user = null;
    SystemConfig::setValue('bEnabledEvents', '1');
    $db->exec('ALTER TABLE event_types DROP COLUMN type_defrecurDOY');
    $found = $groups();
    Assert::same([], $found['event types linked to these groups']['items']);
    Assert::contains('could not be loaded', $found['volunteer teams for these groups']['help']);
} finally {
    unset($_SESSION['AuthenticationProvider']);
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
}
