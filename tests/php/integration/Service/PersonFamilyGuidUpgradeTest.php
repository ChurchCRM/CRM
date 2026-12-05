<?php

declare(strict_types=1);

use ChurchCRM\Authentication\AuthenticationProviders\LocalAuthentication;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\ConfigQuery;
use ChurchCRM\model\ChurchCRM\Family;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\Service\DemoDataService;
use ChurchCRM\Utils\SQLUtils;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Map\TableMap;
use Propel\Runtime\Propel;
use Tester\Assert;

require dirname(__DIR__) . '/bootstrap.php';

$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $user, $password);
$schema = 'guid_test_' . bin2hex(random_bytes(6));
$admin->exec("CREATE DATABASE `$schema` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$container = Propel::getServiceContainer();

try {
    $manager = new ConnectionManagerSingle('default');
    $manager->setConfiguration(['dsn' => $dsn . ';dbname=' . $schema . ';charset=utf8mb4', 'user' => $user, 'password' => $password,
        // The app drops this mode on every connection; MySQL enables it by default.
        'settings' => ['queries' => ["SET sql_mode=(SELECT REPLACE(@@sql_mode,'ONLY_FULL_GROUP_BY',''))"]]]);
    $container->setAdapterClass('default', 'mysql');
    $container->setConnectionManager($manager);
    $container->setDefaultDatasource('default');
    require APP_ROOT . '/ChurchCRM/Config/PropelDatabaseMap.php';

    $connection = Propel::getWriteConnection('default');
    SQLUtils::sqlImport(APP_ROOT . '/mysql/install/Install.sql', $connection);
    SystemURLs::init('', [], APP_ROOT);
    SystemConfig::init(ConfigQuery::create()->find());
    $_SESSION = [];

    $existingGuid = 'f20de851-d2cd-49a7-86ae-b2817d6c9e36';
    $uuid4 = '~^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$~';
    $readGuids = static function () use ($connection): array {
        return [
            'people' => $connection->query('SELECT per_ID, per_Guid FROM person_per ORDER BY per_ID')->fetchAll(PDO::FETCH_KEY_PAIR),
            'families' => $connection->query('SELECT fam_ID, fam_Guid FROM family_fam ORDER BY fam_ID')->fetchAll(PDO::FETCH_KEY_PAIR),
        ];
    };
    $assertGuids = static function (array $guids) use ($uuid4): void {
        $values = array_merge(array_values($guids['people']), array_values($guids['families']));
        foreach ($values as $guid) {
            Assert::type('string', $guid);
            Assert::match($uuid4, $guid);
        }
        Assert::same($values, array_unique($values));
    };

    Assert::match($uuid4, $readGuids()['people'][1]);
    $family = (new Family())->fromArray(['Name' => 'GUID family', 'DateEntered' => new DateTime(), 'Guid' => $existingGuid]);
    $family->save();
    $person = (new Person())->fromArray([
        'FirstName' => 'GUID', 'LastName' => 'Person', 'DateEntered' => new DateTime(),
        'FamId' => $family->getId(), 'ExternalId' => 'member-123', 'Guid' => $existingGuid,
    ]);
    $person->save();

    foreach ([$person, $family] as $record) {
        $guid = $record->getGuid();
        Assert::match($uuid4, $guid);
        Assert::notSame($existingGuid, $guid);
        $record->fromArray(['Guid' => $existingGuid, 'EditedBy' => 1])->save();
        Assert::same($guid, $record->getGuid());
        foreach ([TableMap::TYPE_PHPNAME, TableMap::TYPE_CAMELNAME, TableMap::TYPE_FIELDNAME, TableMap::TYPE_COLNAME, TableMap::TYPE_NUM] as $keyType) {
            $key = $record::TABLE_MAP::translateFieldName('Guid', TableMap::TYPE_PHPNAME, $keyType);
            Assert::false(array_key_exists($key, $record->toArray($keyType)));
        }
    }
    Assert::same('member-123', $person->toArray()['ExternalId']);
    $guids = $readGuids();
    Assert::same($person->getGuid(), $guids['people'][$person->getId()]);
    Assert::same($family->getGuid(), $guids['families'][$family->getId()]);
    Propel::disableInstancePooling();
    Assert::same($person->getGuid(), PersonQuery::create()->findPk($person->getId())->getGuid());
    Assert::same($family->getGuid(), FamilyQuery::create()->findPk($family->getId())->getGuid());

    // The demo loader saves groups, which only a signed-in administrator may do.
    $provider = new LocalAuthentication();
    (new ReflectionProperty($provider, 'currentUserId'))->setValue($provider, 1);
    $_SESSION['AuthenticationProvider'] = $provider;

    // The demo loader also reads legacy calendar CSVs that emit PHP 8.4 deprecations.
    $reporting = error_reporting();
    error_reporting($reporting & ~E_DEPRECATED);
    try {
        $demo = (new DemoDataService())->importDemoData();
    } finally {
        error_reporting($reporting);
    }
    Assert::true($demo['success'], implode("\n", $demo['errors']));
    Assert::true($demo['imported']['people'] > 0);
    Assert::true($demo['imported']['families'] > 0);
    $freshGuids = $readGuids();
    $assertGuids($freshGuids);

    $connection->exec('ALTER TABLE person_per DROP COLUMN per_Guid');
    $connection->exec('ALTER TABLE family_fam DROP COLUMN fam_Guid');
    Assert::same('GUID', PersonQuery::create()->findPk($person->getId())->toArray()['FirstName']);
    Assert::same('GUID family', FamilyQuery::create()->findPk($family->getId())->toArray()['Name']);

    $connection->exec('ALTER TABLE person_per ADD COLUMN per_Guid CHAR(36) CHARACTER SET ascii DEFAULT NULL');
    $connection->prepare('UPDATE person_per SET per_Guid = ? WHERE per_ID = 1')->execute([$existingGuid]);
    $connection->prepare("UPDATE person_per SET per_Guid = '' WHERE per_ID = ?")->execute([$person->getId()]);
    $upgradePath = '/mysql/upgrade/7.9.0-person-family-guids.php';
    $manifest = json_decode(file_get_contents(APP_ROOT . '/mysql/upgrade.json'), true, flags: JSON_THROW_ON_ERROR);
    Assert::contains($upgradePath, $manifest['current']['scripts']);
    $upgrade = static function () use ($connection, $upgradePath): void {
        require APP_ROOT . $upgradePath;
    };
    $upgrade();
    Assert::false($connection->isInTransaction());

    $upgraded = $readGuids();
    Assert::same(array_keys($freshGuids['people']), array_keys($upgraded['people']));
    Assert::same(array_keys($freshGuids['families']), array_keys($upgraded['families']));
    Assert::same($existingGuid, $upgraded['people'][1]);
    $assertGuids($upgraded);

    $upgrade();
    Assert::false($connection->isInTransaction());
    Assert::same($upgraded, $readGuids());
    Assert::exception(static fn () => $connection->prepare('UPDATE person_per SET per_Guid = ? WHERE per_ID = ?')->execute([$existingGuid, $person->getId()]), PDOException::class);
    Assert::exception(static fn () => $connection->prepare('INSERT INTO family_fam (fam_DateEntered, fam_Guid) VALUES (NOW(), ?)')->execute([$upgraded['families'][$family->getId()]]), PDOException::class);
} finally {
    $container->closeConnections();
    $admin->exec("DROP DATABASE `$schema`");
}
