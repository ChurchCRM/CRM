<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\ConfigQuery;
use ChurchCRM\model\ChurchCRM\Family;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\Utils\SQLUtils;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;
use Tester\Assert;

require dirname(__DIR__) . '/bootstrap.php';

$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $user, $password);
$schema = 'messenger_test_' . bin2hex(random_bytes(6));
$admin->exec("CREATE DATABASE `$schema` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$container = Propel::getServiceContainer();

try {
    $manager = new ConnectionManagerSingle('default');
    $manager->setConfiguration(['dsn' => $dsn . ';dbname=' . $schema . ';charset=utf8mb4', 'user' => $user, 'password' => $password]);
    $container->setAdapterClass('default', 'mysql');
    $container->setConnectionManager($manager);
    $container->setDefaultDatasource('default');
    Propel::disableInstancePooling();
    require APP_ROOT . '/ChurchCRM/Config/PropelDatabaseMap.php';

    $connection = Propel::getWriteConnection('default');
    SQLUtils::sqlImport(APP_ROOT . '/mysql/install/Install.sql', $connection);
    SystemURLs::init('', [], APP_ROOT);
    SystemConfig::init(ConfigQuery::create()->find());
    $_SESSION = [];

    $family = (new Family())->fromArray(['Name' => 'Messenger family', 'DateEntered' => new DateTime(), 'Telegram' => 'fam_tg', 'Facebook' => 'fam_fb', 'Max' => 'fam_max', 'Vk' => 'fam_vk']);
    $family->save();
    $person = (new Person())->fromArray(['FirstName' => 'Messenger', 'LastName' => 'Person', 'DateEntered' => new DateTime(), 'FamId' => $family->getId(), 'Telegram' => 'per_tg', 'Max' => 'per_max', 'Vk' => 'per_vk']);
    $person->save();

    // Clearing a field on a freshly loaded record stores NULL.
    PersonQuery::create()->findPk($person->getId())->setTelegram(null)->setMax(null)->setVk(null)->save();
    FamilyQuery::create()->findPk($family->getId())->setFacebook(null)->setTelegram(null)->setMax(null)->setVk(null)->save();
    Assert::same([null, null, null], array_values($connection->query("SELECT per_Telegram, per_Max, per_VK FROM person_per WHERE per_ID = {$person->getId()}")->fetch(PDO::FETCH_ASSOC)));
    Assert::same([null, null, null, null], array_values($connection->query("SELECT fam_Facebook, fam_Telegram, fam_Max, fam_VK FROM family_fam WHERE fam_ID = {$family->getId()}")->fetch(PDO::FETCH_ASSOC)));

    // Upgrade scripts that ran before these columns existed still load people and families.
    $connection->exec('ALTER TABLE person_per DROP COLUMN per_Telegram, DROP COLUMN per_Max, DROP COLUMN per_VK');
    $connection->exec('ALTER TABLE family_fam DROP COLUMN fam_Facebook, DROP COLUMN fam_Telegram, DROP COLUMN fam_Max, DROP COLUMN fam_VK');
    Assert::same('Messenger', PersonQuery::create()->filterById([$person->getId()])->find()->getFirst()->getFirstName());
    Assert::same('Messenger family', FamilyQuery::create()->filterById([$family->getId()])->find()->getFirst()->getName());
} finally {
    $container->closeConnections();
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
}
