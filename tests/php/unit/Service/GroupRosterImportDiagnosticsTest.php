<?php

declare(strict_types=1);

use ChurchCRM\model\ChurchCRM\Map\GroupTableMap;
use ChurchCRM\model\ChurchCRM\Map\ListOptionTableMap;
use ChurchCRM\model\ChurchCRM\Map\PersonTableMap;
use ChurchCRM\Service\GroupRosterImportService;
use League\Csv\Reader;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

$container = Propel::getServiceContainer();
$container->setAdapterClass('default', 'sqlite');
$manager = new ConnectionManagerSingle('default');
$manager->setConfiguration(['dsn' => 'sqlite::memory:', 'user' => '', 'password' => '']);
$container->setConnectionManager($manager);
$container->setDefaultDatasource('default');
$container->initDatabaseMaps(['default' => [GroupTableMap::class, ListOptionTableMap::class, PersonTableMap::class]]);
$db = Propel::getConnection('default');
$db->exec('CREATE TABLE group_grp (grp_ID INTEGER PRIMARY KEY, grp_Type INTEGER, grp_RoleListID INTEGER, grp_DefaultRole INTEGER, grp_Name TEXT, grp_Description TEXT, grp_hasSpecialProps INTEGER, grp_active INTEGER, grp_include_email_export INTEGER, grp_ministry_id INTEGER, import_batch_id INTEGER)');
$db->exec("INSERT INTO group_grp VALUES (1, 3, 1, 1, 'Duplicate Team', '', 0, 1, 0, NULL, NULL), (2, 3, 2, 1, 'duplicate team', '', 0, 1, 0, NULL, NULL)");
$db->exec('CREATE TABLE person_per (per_ID INTEGER PRIMARY KEY, per_ExternalID TEXT, per_FirstName TEXT, per_MiddleName TEXT, per_LastName TEXT, per_DateDeceased TEXT)');
$db->exec("INSERT INTO person_per VALUES (1, 'P1', 'Existing', '', 'Person', NULL)");
$db->exec('CREATE TABLE person2group2role_p2g2r (p2g2r_grp_ID INTEGER, p2g2r_per_ID INTEGER)');
$db->exec('CREATE TABLE list_lst (lst_ID INTEGER, lst_OptionID INTEGER, lst_OptionSequence INTEGER, lst_OptionName TEXT, import_batch_id INTEGER)');
$db->exec("INSERT INTO list_lst VALUES (3, 3, 1, 'General', NULL)");

// Planning and executing a rejected row must not make any writes.
$db->exec('PRAGMA query_only = ON');
$long = str_repeat('x', 51);
$csv = Reader::fromString(implode("\n", [
    'Group,Person',
    ',Missing A',
    $long . ',P1',
    ' DUPLICATE TEAM ,Missing B',
    'Unmatched New Group,Missing C',
    $long . ',Missing D',
    ',P1',
    'duplicate team,P1',
]))->setHeaderOffset(0);
$roster = new GroupRosterImportService($db, null);
$plan = $roster->plan($csv, ['Group' => 'Group', 'Person' => 'Person'], []);
$preview = $roster->preview($plan);

Assert::same([2, 4, 5, 6], array_column($preview['unmatched'], 'line'));
Assert::same([2, 3, 4, 6, 7, 8], $preview['unresolved']);
Assert::same(
    [[2, 'blank'], [3, 'too_long'], [4, 'ambiguous'], [6, 'too_long'], [7, 'blank'], [8, 'ambiguous']],
    array_map(static fn (array $detail): array => [$detail['line'], $detail['reason']], $preview['unresolvedDetails'])
);
Assert::same([], $preview['groups']);
Assert::same([], $preview['newGroups']);
Assert::same([], $preview['rowPreview']);
Assert::same([
    'groupsCreated' => 0,
    'membershipsAdded' => 0,
    'membershipsSkipped' => 0,
    'unresolvedGroupRows' => 6,
    'blockedTeachers' => [],
    'unmatchedPeopleRows' => [2, 4, 5, 6],
], $roster->execute($plan, 1));

// Resolving a person does not make their ambiguous group valid.
$resolved = $roster->plan($csv, ['Group' => 'Group', 'Person' => 'Person'], [4 => 1]);
Assert::same([2, 5, 6], array_column($resolved['unmatched'], 'line'));
Assert::same([2, 3, 4, 6, 7, 8], $resolved['unresolved']);
Assert::same([], $resolved['rows']);

// A good row remains eligible for import, unlike a valid new group with no person.
$mixedCsv = Reader::fromString("Group,Person\nValid Team,P1\n,Missing A\nUnmatched New Group,Missing B")->setHeaderOffset(0);
$mixed = new GroupRosterImportService($db, 3);
$mixedPreview = $mixed->preview($mixed->plan($mixedCsv, ['Group' => 'Group', 'Person' => 'Person'], []));
Assert::same(['Valid Team'], $mixedPreview['newGroups']);
Assert::same([2], array_column($mixedPreview['rowPreview'], 'line'));
Assert::same([3], $mixedPreview['unresolved']);
Assert::same([3, 4], array_column($mixedPreview['unmatched'], 'line'));
