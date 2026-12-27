<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\User;
use ChurchCRM\model\ChurchCRM\UserQuery;
use ChurchCRM\Utils\SQLUtils;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;
use Tester\Assert;

require dirname(__DIR__, 2) . '/integration/bootstrap.php';

$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$schema = 'api_key_issue_test_' . bin2hex(random_bytes(6));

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

    $stored = static fn (): array => $db->query('SELECT usr_ApiKey, usr_ApiKeyPrefix FROM user_usr WHERE usr_per_ID = 1')->fetch(PDO::FETCH_NUM);

    // A login that verified the password issues a key the application recognizes.
    $key = UserQuery::create()->findPk(1)->issueApiKeyForVerifiedPassword();
    Assert::type('string', $key);
    Assert::same([User::hashApiKey($key), substr($key, 0, 8)], $stored());

    // A reset that commits after the login checked the old password leaves no key behind.
    $verified = UserQuery::create()->findPk(1);
    $reset = UserQuery::create()->findPk(1);
    $reset->updatePassword('Copper!Willow-reset');
    $reset->save();
    Assert::same([null, null], $stored(), 'The reset revoked the key');
    Assert::null($verified->issueApiKeyForVerifiedPassword(), 'A login verified before the reset gets no key');
    Assert::same([null, null], $stored(), 'No key was written after the reset');
} finally {
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
}
