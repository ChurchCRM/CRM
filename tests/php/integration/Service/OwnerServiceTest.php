<?php

declare(strict_types=1);

use ChurchCRM\Authorization\AuthorizationService;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\ConfigQuery;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\model\ChurchCRM\UserQuery;
use ChurchCRM\Portal\Auth\SignInEmailPolicy;
use ChurchCRM\Service\OwnerService;
use ChurchCRM\Service\PersonMergeService;
use ChurchCRM\Service\PersonSignInService;
use ChurchCRM\Service\UserRoleService;
use ChurchCRM\Service\UserService;
use ChurchCRM\Utils\SQLUtils;
use ChurchCRM\Utils\VersionUtils;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Connection\ConnectionWrapper;
use Propel\Runtime\Connection\PdoConnection;
use Propel\Runtime\Propel;
use Tester\Assert;

require dirname(__DIR__, 2) . '/integration/bootstrap.php';

$dsn = getenv('UPGRADE_TEST_DSN');
$dbUser = getenv('UPGRADE_TEST_USER');
$dbPassword = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $dbUser, $dbPassword, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$schema = 'owner_service_test_' . bin2hex(random_bytes(6));

try {
    $admin->exec("CREATE DATABASE `$schema`");
    $db = new PDO($dsn . ';dbname=' . $schema, $dbUser, $dbPassword, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    SQLUtils::sqlImport(APP_ROOT . '/mysql/install/Install.sql', $db);
    $db->prepare('INSERT INTO version_ver (ver_version, ver_update_start, ver_update_end) VALUES (?, NOW(), NOW())')->execute([VersionUtils::getInstalledVersion()]);
    $container = Propel::getServiceContainer();
    $container->closeConnections();
    $container->setAdapterClass('default', 'mysql');
    $manager = new ConnectionManagerSingle('default');
    $manager->setConfiguration(['dsn' => $dsn . ';dbname=' . $schema, 'user' => $dbUser, 'password' => $dbPassword]);
    $container->setConnectionManager($manager);
    $container->setDefaultDatasource('default');
    Propel::disableInstancePooling();
    require APP_ROOT . '/ChurchCRM/Config/PropelDatabaseMap.php';
    SystemURLs::init('', ['http://localhost/'], APP_ROOT);
    SystemConfig::init(ConfigQuery::create()->find());
    SystemConfig::setValue('sAuthorizationMode', 'both');

    $db->exec("INSERT INTO person_per (per_ID, per_FirstName, per_LastName, per_DateEntered) VALUES (2, 'Ann', 'Admin', NOW()), (3, 'Stan', 'Staff', NOW())");
    $db->exec("INSERT INTO user_usr (usr_per_ID, usr_UserName, usr_Admin) VALUES (2, 'ann.admin', 1), (3, 'stan.staff', 0)");
    $db->prepare('UPDATE user_usr SET usr_Password = ?')->execute([password_hash('owner-test-value', PASSWORD_BCRYPT)]);
    $user = static fn (int $id) => UserQuery::create()->findPk($id);
    $owners = static fn (): array => $db->query('SELECT usr_per_ID FROM user_usr WHERE usr_IsOwner = 1')->fetchAll(PDO::FETCH_COLUMN);
    $service = new OwnerService();
    $refused = static fn (callable $change, string $message) => Assert::exception($change, RuntimeException::class, $message);

    // Another administrator cannot take the Owner's place, remove them, or change their roles.
    Assert::false($service->mayChoose($user(2)));
    $refused(static fn () => $service->choose($user(2), 2, 'owner-test-value'), 'Only the Owner can choose a new Owner.');
    Assert::same("Only the Owner can change the Owner's login.", (new UserService())->getUserDeletionBlockedReason($user(1), $user(2)));
    Assert::null((new UserService())->getUserDeletionBlockedReason($user(2), $user(1)));
    foreach ([1, 2] as $actor) {
        Assert::same('The Owner can already do everything.', (new UserRoleService())->refusal($user($actor), $user(1)));
    }

    $owner = PersonQuery::create()->findPk(1);
    $emails = new SignInEmailPolicy();
    Assert::same("Only the Owner can change the Owner's login.", $emails->changeRefusal($owner, 'taken@example.com', $user(2)));
    Assert::null($emails->changeRefusal($owner, 'mine@example.com', $user(1)));
    Assert::exception(static fn (): array => (new PersonSignInService())->disable($owner, $user(2), 'test'), DomainException::class, "Only the Owner can change the Owner's login.");

    // Another administrator's save of the user editor changes nothing on the Owner's login.
    $con = Propel::getWriteConnection('default');
    $rename = static fn (int $actor) => $con->transaction(static fn (): array => (new UserService())->saveEditorChanges(new UserRoleService(), $user($actor), $user(1), 'renamed.owner', [], null, [], [], [], $con));
    $ownerName = $user(1)->getUserName();
    $refused(static fn () => $rename(2), "Only the Owner can change the Owner's login.");
    Assert::same($ownerName, $user(1)->getUserName());
    $rename(1);
    Assert::same('renamed.owner', $user(1)->getUserName());

    // Marking the Owner deceased or inactive opens their place, so staff cannot.
    Assert::same('Only an administrator can mark the Owner inactive or deceased.', OwnerService::statusRefusal(1, $user(3)));
    Assert::null(OwnerService::statusRefusal(1, $user(2)));
    Assert::null(OwnerService::statusRefusal(2, $user(3)));

    // A merge cannot do it as a side effect.
    $db->exec("INSERT INTO person_per (per_ID, per_FirstName, per_LastName, per_DateEntered, per_DateDeceased) VALUES (4, 'Olive', 'Owner', NOW(), CURDATE())");
    $blockers = static fn (int $keep, int $duplicate, int $actor): string => implode(' ', (new PersonMergeService())->preview(PersonQuery::create()->findPk($keep), PersonQuery::create()->findPk($duplicate), $actor)['blockers']);
    Assert::contains("whose login is the Owner's", $blockers(1, 4, 1));
    // Nor can another administrator change the email that receives the Owner's password reset.
    $db->exec("UPDATE person_per SET per_DateDeceased = NULL, per_Email = 'other@example.test' WHERE per_ID = 4");
    Assert::same("Only the Owner can change the Owner's login.", $blockers(1, 4, 2));
    Assert::same("Only the Owner can change the Owner's login.", $blockers(4, 1, 2));
    Assert::same('', $blockers(1, 4, 1));
    $db->exec('DELETE FROM person_per WHERE per_ID = 4');

    // The Owner hands over with their password, to an administrator who can sign in.
    $refused(static fn () => $service->choose($user(1), 2, 'wrong'), 'That is not your password.');
    $refused(static fn () => $service->choose($user(1), 3, 'owner-test-value'), 'Choose an administrator who can sign in.');
    Assert::same([1], $owners());
    $db->exec('UPDATE user_usr SET usr_Admin = 1, usr_Finance = 1 WHERE usr_per_ID = 1');

    // With the administrator role disabled the Owner would keep nothing, whether or not they already hold it.
    $db->exec("UPDATE role_rol SET rol_Disabled = 1 WHERE rol_Key = 'administrator'");
    $wouldLoseAccess = 'The Church Administrator role is disabled, and you need it to stay an administrator. Enable the role, then choose the new Owner.';
    $refused(static fn () => $service->choose($user(1), 2, 'owner-test-value'), $wouldLoseAccess);
    $db->exec("INSERT INTO user_role_uro (uro_usr_ID, uro_rol_ID, uro_AssignedAt) SELECT 1, rol_ID, NOW() FROM role_rol WHERE rol_Key = 'administrator'");
    $refused(static fn () => $service->choose($user(1), 2, 'owner-test-value'), $wouldLoseAccess);
    Assert::same([1], $owners());
    Assert::same('1', (string) $db->query('SELECT usr_Finance FROM user_usr WHERE usr_per_ID = 1')->fetchColumn(), 'a refused hand-over changes nothing');
    $db->exec('DELETE FROM user_role_uro');
    $db->exec("UPDATE role_rol SET rol_Disabled = 0 WHERE rol_Key = 'administrator'");

    $service->choose($user(1), 2, 'owner-test-value');
    Assert::same([], (new AuthorizationService())->legacySwitchRoleKeys($user(1)), 'old permissions do not come back with the hand-over');
    Assert::false($user(1)->isFinanceEnabled());
    Assert::same([2], $owners(), 'there is only ever one Owner');
    Assert::true($user(1)->isAdmin(), 'the previous Owner stays an administrator');
    Assert::same([1 => ['administrator']], (new UserRoleService())->rolesByUser());
    Assert::same([['owner.changed', '1', '2'], ['legacy.revoked', '1', '1'], ['legacy.revoked', '1', '1'], ['role.assigned', '1', '1']], array_map(
        static fn (array $row): array => array_map(strval(...), $row),
        $db->query('SELECT rau_Action, rau_Actor_usr_ID, rau_Subject_usr_ID FROM role_audit_rau')->fetchAll(PDO::FETCH_NUM),
    ));

    // An Owner who can no longer sign in leaves the place open to any administrator, not to staff.
    $db->exec('UPDATE user_usr SET usr_Admin = 0 WHERE usr_per_ID = 2');
    $db->exec('UPDATE person_per SET per_DateDeceased = CURDATE() WHERE per_ID = 2');
    Assert::true($service->isVacant());
    $refused(static fn () => $service->choose($user(3), 3, ''), 'Only the Owner can choose a new Owner.');
    // The change is emailed to administrators and to the church's own address, once each.
    $db->exec("UPDATE person_per SET per_Email = CONCAT('person', per_ID, '@example.test')");
    foreach (['bEnabledEmail' => '1', 'sSMTPHost' => '127.0.0.1:1', 'iSMTPTimeout' => '1', 'sChurchEmail' => 'office@example.test'] as $name => $value) {
        SystemConfig::setValue($name, $value);
    }
    $service->choose($user(1), 1, '');
    Assert::same([1], $owners());
    $db->exec('UPDATE person_per SET per_DateDeceased = NULL WHERE per_ID = 2');
    Assert::true($user(2)->isAdmin(), 'an Owner replaced by another administrator stays an administrator');
    Assert::same(['role.assigned', '1', '2'], array_map(strval(...), $db->query("SELECT rau_Action, rau_Actor_usr_ID, rau_Subject_usr_ID FROM role_audit_rau ORDER BY rau_ID DESC LIMIT 1")->fetch(PDO::FETCH_NUM)));
    $told = $db->query("SELECT eml_Address FROM email_log_eml WHERE eml_Kind = 'ownerchanged' ORDER BY eml_Address")->fetchAll(PDO::FETCH_COLUMN);
    Assert::contains('office@example.test', $told);
    Assert::contains('person1@example.test', $told);
    Assert::same(array_unique($told), $told);
    Assert::same([2 => ['administrator']], (new UserRoleService())->rolesByUser(), 'the Owner is shown without other roles');

    // Marking the Owner inactive or deceased tells the same people, once each; anyone else's status tells nobody.
    $statusMail = static fn (): array => $db->query("SELECT eml_Address, eml_Subject FROM email_log_eml WHERE eml_Kind = 'ownerstatus' ORDER BY eml_ID")->fetchAll(PDO::FETCH_NUM);
    $service->notifyStatusChange(3, $user(1), false);
    Assert::same([], $statusMail());
    $service->notifyStatusChange(1, $user(1), true);
    $told = array_column($statusMail(), 0);
    Assert::contains('office@example.test', $told);
    Assert::contains('person1@example.test', $told);
    Assert::same(array_unique($told), $told);
    Assert::same(['The ChurchCRM Owner was marked deceased'], array_values(array_unique(array_column($statusMail(), 1))));
    SystemConfig::setValue('bEnabledEmail', '0');
    $service->notifyStatusChange(1, $user(1), false);
    Assert::same(count($told), count($statusMail()), 'nothing is sent while email is off');

    // An inactive Owner who holds a disabled Church Administrator role keeps that one assignment.
    $db->exec('UPDATE user_usr SET usr_IsOwner = (usr_per_ID = 2)');
    $db->exec('UPDATE user_usr SET usr_Admin = 1 WHERE usr_per_ID = 1');
    $db->exec("UPDATE role_rol SET rol_Disabled = 1 WHERE rol_Key = 'administrator'");
    $db->exec('UPDATE person_per SET per_DateDeactivated = CURDATE() WHERE per_ID = 2');
    $lastAudit = (int) $db->query('SELECT MAX(rau_ID) FROM role_audit_rau')->fetchColumn();
    $service->choose($user(1), 1, '');
    Assert::same([1], $owners());
    Assert::same(['1'], array_map(strval(...), $db->query("SELECT COUNT(*) FROM user_role_uro JOIN role_rol ON rol_ID = uro_rol_ID WHERE uro_usr_ID = 2 AND rol_Key = 'administrator'")->fetchAll(PDO::FETCH_COLUMN)));
    Assert::same(['owner.changed'], $db->query("SELECT rau_Action FROM role_audit_rau WHERE rau_ID > $lastAudit")->fetchAll(PDO::FETCH_COLUMN));

    // A claim that fails after the mode save leaves the sign-in on the committed mode, so a legacy administrator keeps access.
    $db->exec('DELETE FROM user_usr WHERE usr_per_ID <> 1');
    $db->exec('UPDATE user_usr SET usr_IsOwner = 0, usr_Admin = 1');
    SystemConfig::setValue('sAuthorizationMode', 'both');
    $lastAudit = (int) $db->query('SELECT MAX(rau_ID) FROM role_audit_rau')->fetchColumn();
    $failing = new class (new PdoConnection($dsn . ';dbname=' . $schema, $dbUser, $dbPassword)) extends ConnectionWrapper {
        public ?string $modeAtCommit = null;

        public function commit(): bool
        {
            if ($this->nestedTransactionCount === 1) {
                $this->modeAtCommit = SystemConfig::getValue('sAuthorizationMode');
                throw new RuntimeException('commit failed');
            }

            return parent::commit();
        }
    };
    $failing->setName('default');
    $manager->setConnection($failing);
    Propel::enableInstancePooling();
    $login = $user(1);
    $service->claimForOnlyLogin($login);
    Assert::same('roles-only', $failing->modeAtCommit, 'the claim failed after the mode save');
    Assert::same('both', SystemConfig::getValue('sAuthorizationMode'));
    Assert::true($login->isAdmin(), 'legacy access is kept');
    Assert::same([], $owners());
    Assert::same($lastAudit, (int) $db->query('SELECT MAX(rau_ID) FROM role_audit_rau')->fetchColumn());
} finally {
    Propel::getServiceContainer()->closeConnections();
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
}
