<?php

declare(strict_types=1);

use ChurchCRM\Bootstrapper;
use ChurchCRM\Exceptions\CreateRefusedException;
use ChurchCRM\model\ChurchCRM\ListOptionQuery;
use ChurchCRM\model\ChurchCRM\Map\PersonTableMap;
use ChurchCRM\model\ChurchCRM\PersonCustomMaster;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\model\ChurchCRM\UserQuery;
use ChurchCRM\Service\CustomFieldService;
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
$name = 'person_refusal_' . bin2hex(random_bytes(6));
$admin->exec("CREATE DATABASE `$name`");

try {
    // An empty database is installed by the bootstrap.
    Bootstrapper::init($host[1], $port[1] ?? null, $user, $password, $name, '', false, ['http://localhost/']);
    $staff = UserQuery::create()->findPk(1);
    $service = new PersonCreateService();
    $connection = Propel::getWriteConnection(PersonTableMap::DATABASE_NAME);

    // Saving a Group model needs a signed-in user, so the rows are written directly.
    $admin->exec("INSERT INTO `$name`.group_grp (grp_Name, grp_RoleListID, grp_DefaultRole) VALUES ('Choir', 100, 1)");
    $groupId = (int) $admin->lastInsertId();
    $admin->exec("INSERT INTO `$name`.list_lst (lst_ID, lst_OptionID, lst_OptionSequence, lst_OptionName) VALUES (100, 1, 1, 'Member')");
    $errors = [];
    $reviewed = $service->normalizePerson(
        ['firstName' => 'Ada', 'groups' => [['groupId' => $groupId, 'roleId' => 1, 'roleName' => 'Member']]],
        'person.',
        'Sample',
        $staff,
        $errors
    );
    Assert::same([], $errors);

    $people = PersonQuery::create()->count();
    $save = static function () use ($service, $reviewed, $staff, $connection): void {
        $connection->beginTransaction();
        try {
            $service->savePerson($reviewed, 0, 'person.', $staff, $connection);
        } finally {
            $connection->rollBack();
        }
    };
    $role = ListOptionQuery::create()->filterById(100)->filterByOptionId(1)->findOne();

    // The id was reused for another role after the user reviewed it.
    $role->setOptionName('Treasurer')->save();
    $e = Assert::exception($save, CreateRefusedException::class);
    Assert::same('person.groups', $e->path);

    // The role was deleted before the group lock was taken.
    $role->delete();
    Assert::exception($save, CreateRefusedException::class);
    Assert::same($people, PersonQuery::create()->count());

    // Nobody is signed in, so every custom field is restricted here.
    (new PersonCustomMaster())->setId('c1')->setName('Restricted')->setTypeId(3)->setOrder(1)->setFieldSecurity(1)->save();
    $check = static fn (mixed $value): array => (new CustomFieldService())->checkCreateValues('person', ['c1' => $value]);
    Assert::hasKey('c1', $check('entered')['errors']);
    Assert::hasKey('c1', $check(42)['errors']);
    Assert::same(['values' => [], 'errors' => []], $check(''));

    $fields = new class () extends CustomFieldService {
        public function canView(?int $fieldSecurityOptionId): bool
        {
            return $fieldSecurityOptionId === 1;
        }

        public function savePersonValues(int $personId, array $submitted): array
        {
            Assert::fail('The writer must not be called with a restricted field.');
        }
    };
    Propel::enableInstancePooling();
    $reviewedValues = $fields->checkCreateValues('person', ['c1' => 'restricted later'])['values'];
    Assert::same(['c1' => 'restricted later'], $reviewedValues);
    $admin->exec("UPDATE `$name`.person_custom_master SET custom_FieldSec = 2 WHERE custom_Field = 'c1'");
    $connection->beginTransaction();
    try {
        $e = Assert::exception(static fn () => $fields->saveCreateValues('person', 1, $reviewedValues), CreateRefusedException::class);
        Assert::same('customFields.c1', $e->path);
    } finally {
        $connection->rollBack();
    }
} finally {
    Propel::getServiceContainer()->closeConnections();
    $admin->exec("DROP DATABASE IF EXISTS `$name`");
}
