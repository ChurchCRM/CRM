<?php

declare(strict_types=1);

use ChurchCRM\Authentication\AuthenticationProviders\LocalAuthentication;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\ConfigQuery;
use ChurchCRM\model\ChurchCRM\User;
use ChurchCRM\model\ChurchCRM\UserQuery;
use ChurchCRM\Service\FirstWalkService;
use ChurchCRM\Utils\SQLUtils;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;
use Tester\Assert;

require dirname(__DIR__) . '/bootstrap.php';

$dsn = getenv('UPGRADE_TEST_DSN');
$dbUser = getenv('UPGRADE_TEST_USER');
$dbPassword = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $dbUser, $dbPassword);
$schema = 'first_walk_test_' . bin2hex(random_bytes(6));
$admin->exec("CREATE DATABASE `$schema` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$container = Propel::getServiceContainer();

try {
    $manager = new ConnectionManagerSingle('default');
    $manager->setConfiguration(['dsn' => $dsn . ';dbname=' . $schema . ';charset=utf8mb4', 'user' => $dbUser, 'password' => $dbPassword]);
    $container->setAdapterClass('default', 'mysql');
    $container->setConnectionManager($manager);
    $container->setDefaultDatasource('default');
    require APP_ROOT . '/ChurchCRM/Config/PropelDatabaseMap.php';

    $connection = Propel::getWriteConnection('default');
    SQLUtils::sqlImport(APP_ROOT . '/mysql/install/Install.sql', $connection);
    SystemURLs::init('', [], APP_ROOT);
    SystemConfig::init(ConfigQuery::create()->find());
    $_SESSION = [];
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';

    $load = static function (): User {
        Propel::disableInstancePooling();

        return UserQuery::create()->findPk(1);
    };
    $state = static fn (): array => $connection
        ->query("SELECT setting_value FROM user_settings WHERE user_id = 1 AND setting_name = 'ui.first.walk'")
        ->fetchAll(PDO::FETCH_COLUMN);
    $loginCount = static fn (): int => (int) $connection->query('SELECT usr_LoginCount FROM user_usr WHERE usr_per_ID = 1')->fetchColumn();
    $signIn = static function (User $user): void {
        $provider = new LocalAuthentication();
        (new ReflectionMethod($provider, 'setCurrentUser'))->invoke($provider, $user);
        (new ReflectionMethod($provider, 'prepareSuccessfulLoginOperations'))->invoke($provider);
    };
    $connection->exec('UPDATE user_usr SET usr_LoginCount = 0 WHERE usr_per_ID = 1');

    // A failed write leaves sign-in working and the account still due its tour.
    $connection->exec("CREATE TRIGGER block_walk BEFORE INSERT ON user_settings FOR EACH ROW
        BEGIN IF NEW.setting_name = 'ui.first.walk' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'blocked'; END IF; END");
    $user = $load();
    $signIn($user);
    Assert::same([], $state());
    Assert::same(0, $loginCount());
    // Nothing unsaved is left behind to fail a later save.
    $user->setCurrentDeposit(0)->save();

    $connection->exec('DROP TRIGGER block_walk');
    $signIn($load());
    Assert::same([FirstWalkService::FIRST_STEP], $state());
    Assert::same(1, $loginCount());

    // An existing state is kept.
    $connection->exec("UPDATE user_settings SET setting_value = 'skipped' WHERE user_id = 1 AND setting_name = 'ui.first.walk'");
    Assert::true(FirstWalkService::startForNewAccount($load()));
    Assert::same(['skipped'], $state());

    // Two first sign-ins holding the same unstarted account.
    $connection->exec("DELETE FROM user_settings WHERE user_id = 1 AND setting_name = 'ui.first.walk'");
    $first = $load();
    $second = $load();
    $first->getUserSettings();
    $second->getUserSettings();
    Assert::true(FirstWalkService::startForNewAccount($first));
    Assert::true(FirstWalkService::startForNewAccount($second));
    Assert::same([FirstWalkService::FIRST_STEP], $state());
    Assert::same(FirstWalkService::FIRST_STEP, $second->getSettingValue(FirstWalkService::SETTING));

    // The other sign-in's row commits between this one's check and its insert.
    $connection->exec("DELETE FROM user_settings WHERE user_id = 1 AND setting_name = 'ui.first.walk'");
    $rival = <<<'PHP'
        $db = new PDO(getenv('RIVAL_DSN'), getenv('UPGRADE_TEST_USER'), getenv('UPGRADE_TEST_PASSWORD'));
        $db->beginTransaction();
        $db->exec("INSERT INTO user_settings (user_id, setting_name, setting_value) VALUES (1, 'ui.first.walk', '3')");
        echo "inserted\n";
        sleep(2);
        $db->commit();
        PHP;
    $process = proc_open(
        [PHP_BINARY, '-r', $rival],
        [1 => ['pipe', 'w']],
        $pipes,
        null,
        getenv() + ['RIVAL_DSN' => $dsn . ';dbname=' . $schema],
    );
    Assert::same("inserted\n", fgets($pipes[1]));
    Assert::true(FirstWalkService::startForNewAccount($load()));
    fclose($pipes[1]);
    Assert::same(0, proc_close($process));
    Assert::same(['3'], $state());
} finally {
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
}
