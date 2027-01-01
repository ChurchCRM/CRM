<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Exceptions\CreateRefusedException;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\model\ChurchCRM\GroupQuery;
use ChurchCRM\model\ChurchCRM\ListOption;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\model\ChurchCRM\UserQuery;
use ChurchCRM\model\ChurchCRM\VolunteerMinistry;
use ChurchCRM\model\ChurchCRM\VolunteerTeam;
use ChurchCRM\Service\FamilyCreateService;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\SQLUtils;
use ChurchCRM\Volunteer\Service\VolunteerClassLinkService;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;
use Tester\Assert;

require dirname(__DIR__, 2) . '/integration/bootstrap.php';

$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$schema = 'family_create_volunteer_' . bin2hex(random_bytes(6));

try {
    $admin->exec("CREATE DATABASE `$schema`");
    $db = new PDO($dsn . ';dbname=' . $schema, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    SQLUtils::sqlImport(APP_ROOT . '/mysql/install/Install.sql', $db);
    $container = Propel::getServiceContainer();
    $container->closeConnections();
    $container->setAdapterClass('default', 'mysql');
    $manager = new ConnectionManagerSingle('default');
    $manager->setConfiguration(['dsn' => $dsn . ';dbname=' . $schema, 'user' => $user, 'password' => $password]);
    $container->setConnectionManager($manager);
    $container->setDefaultDatasource('default');
    Propel::disableInstancePooling();
    require APP_ROOT . '/ChurchCRM/Config/PropelDatabaseMap.php';
    SystemURLs::init('', ['http://localhost/'], APP_ROOT);
    SystemConfig::init();

    $adminUser = UserQuery::create()->findOneByPersonId(1);
    Assert::notNull($adminUser);

    // Create a Sunday School class (group type 4) with Teacher (role 1) and Student (role 2) roles.
    $roleListId = 900;
    foreach ([[1, 'Teacher'], [2, 'Student']] as [$optId, $optName]) {
        $opt = new ListOption();
        $opt->setId($roleListId);
        $opt->setOptionId($optId);
        $opt->setOptionSequence($optId);
        $opt->setOptionName($optName);
        $opt->save();
    }

    $db->exec("INSERT INTO group_grp (grp_Type, grp_RoleListID, grp_DefaultRole, grp_Name, grp_active) VALUES (4, 900, 2, 'Locked Class', 1)");
    $groupId = (int) $db->lastInsertId();
    $class = GroupQuery::create()->findPk($groupId);
    Assert::notNull($class);

    $ministry = new VolunteerMinistry();
    $ministry->setName('Youth Ministry');
    $ministry->setActive(true);
    $ministry->setSundaySchool(true);
    $ministry->setCreatedDate(DateTimeUtils::getNowDateTime());
    $ministry->setCreatedByPersonId((int) $adminUser->getId());
    $ministry->save();

    $team = new VolunteerTeam();
    $team->setMinistryId((int) $ministry->getId());
    $team->setName('Locked Class Team');
    $team->setClassGroupId($groupId);
    $team->setActive(true);
    $team->save();

    $teacherRoleId = VolunteerClassLinkService::teacherRoleId($class);
    Assert::notNull($teacherRoleId);

    $familyName = 'RollbackTestFamily';
    $payload = [
        'family' => ['name' => $familyName],
        'members' => [
            [
                'firstName' => 'Taylor',
                'lastName' => $familyName,
                'groups' => [['groupId' => $groupId, 'roleId' => $teacherRoleId]],
            ],
        ],
    ];

    $service = new FamilyCreateService();
    $beforeFamilies = FamilyQuery::create()->filterByName($familyName)->count();
    $beforePeople = PersonQuery::create()->filterByLastName($familyName)->count();

    /** @var CreateRefusedException $thrown */
    $thrown = Assert::exception(
        static fn () => $service->create($payload, $adminUser),
        CreateRefusedException::class
    );
    Assert::same('members.0.groups', $thrown->path, 'create() reports members.0.groups refusal');
    Assert::same($beforeFamilies, FamilyQuery::create()->filterByName($familyName)->count(), 'Family insert rolled back');
    Assert::same($beforePeople, PersonQuery::create()->filterByLastName($familyName)->count(), 'Person insert rolled back');
} finally {
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
}
