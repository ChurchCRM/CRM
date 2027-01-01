<?php

declare(strict_types=1);

use ChurchCRM\Bootstrapper;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\model\ChurchCRM\Family;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\model\ChurchCRM\UserQuery;
use ChurchCRM\Plugin\Hook\HookManager;
use ChurchCRM\Plugin\Hooks;
use ChurchCRM\Service\FamilyCreateService;
use ChurchCRM\Service\PersonCreateService;
use Propel\Runtime\Propel;
use Tester\Assert;

require dirname(__DIR__, 2) . '/integration/bootstrap.php';

$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
preg_match('/host=([^;]+)/', $dsn, $host);
preg_match('/port=(\d+)/', $dsn, $port);
$admin = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$name = 'person_announce_' . bin2hex(random_bytes(6));
$admin->exec("CREATE DATABASE `$name`");

// Email is off, so every attempted new-person email logs this warning outside any transaction.
$emailAttempts = static fn (): int => array_sum(array_map(
    static fn (string $log): int => substr_count((string) file_get_contents($log), 'New person or family notification email failed {"type":"New Person"'),
    glob(APP_ROOT . '/logs/*.log'),
));

try {
    // An empty database is installed by the bootstrap.
    Bootstrapper::init($host[1], $port[1] ?? null, $user, $password, $name, '', false, ['http://localhost/']);
    PersonQuery::create()->findPk(1)->setEmail('recipient@example.com')->save();
    SystemConfig::setValue('sNewPersonNotificationRecipientIDs', '1');
    $staff = UserQuery::create()->findPk(1);

    $announced = [];
    HookManager::addAction(Hooks::PERSON_CREATED, static function (Person $person) use (&$announced): void {
        $announced[] = $person->getFirstName();
    });
    $single = ['person' => ['firstName' => 'Solo', 'lastName' => 'Sample']];
    $family = ['family' => ['name' => 'Sample'], 'members' => [['firstName' => 'Ada'], ['firstName' => 'Ben']]];

    $before = $emailAttempts();
    (new PersonCreateService())->create($single, $staff);
    (new FamilyCreateService())->create($family, $staff);
    Assert::same(['Solo', 'Ada', 'Ben'], $announced, 'once per person');
    Assert::same($before + 1, $emailAttempts(), 'only the person with no family is emailed');

    // Fails after the person row is inserted, so the whole create rolls back.
    $admin->exec("DROP TABLE `$name`.person_custom");
    $announced = [];
    $people = PersonQuery::create()->count();
    Assert::exception(static fn (): Person => (new PersonCreateService())->create($single, $staff), Throwable::class);
    Assert::exception(static fn (): Family => (new FamilyCreateService())->create($family, $staff), Throwable::class);
    Assert::same($people, PersonQuery::create()->count());
    Assert::same([], $announced, 'no hook for a rolled-back person');
    Assert::same($before + 1, $emailAttempts(), 'no email for a rolled-back person');
} finally {
    Propel::getServiceContainer()->closeConnections();
    $admin->exec("DROP DATABASE IF EXISTS `$name`");
}
