<?php

declare(strict_types=1);

use ChurchCRM\model\ChurchCRM\Group;
use ChurchCRM\model\ChurchCRM\ListOption;
use ChurchCRM\model\ChurchCRM\VolunteerMinistry;
use ChurchCRM\model\ChurchCRM\VolunteerTeam;
use ChurchCRM\Volunteer\Service\VolunteerClassLinkService;
use Tester\Assert;

require dirname(__DIR__, 3) . '/bootstrap.php';

$memo = new ReflectionProperty(VolunteerClassLinkService::class, 'linkedTeamByGroup');
$teacherMemo = new ReflectionProperty(VolunteerClassLinkService::class, 'teacherRoleByList');
$linkedTeam = (new VolunteerTeam())->setName('Linked team');

$prime = function () use ($memo, $linkedTeam): void {
    $memo->setValue(null, [41 => $linkedTeam, 42 => null]);
};

$prime();
Assert::same($linkedTeam, VolunteerClassLinkService::findLinkedTeam(41), 'Remembered team');
Assert::null(VolunteerClassLinkService::findLinkedTeam(42), 'Remembered absence');

$hooks = [
    'saving a team (link, unlink, move)'      => static fn () => (new VolunteerTeam())->postSave(),
    'deleting a team'                         => static fn () => (new VolunteerTeam())->postDelete(),
    'deleting a ministry (its teams cascade)' => static fn () => (new VolunteerMinistry())->postDelete(),
    'deleting a group (the link is set null)' => static fn () => (new Group())->postDelete(),
];

foreach ($hooks as $label => $hook) {
    $prime();
    $hook();
    Assert::same([], $memo->getValue(), $label . ' clears the request memo');
}

VolunteerClassLinkService::beginTeacherRoleCache();
$teacherMemo->setValue(null, [77 => 3, 78 => null]);
Assert::same(3, VolunteerClassLinkService::teacherRoleId((new Group())->setRoleListId(77)), 'Remembered Teacher role');
Assert::null(VolunteerClassLinkService::teacherRoleId((new Group())->setRoleListId(78)), 'Remembered missing Teacher role');

$teacherMemo->setValue(null, [77 => 3, 78 => 5, 79 => 7]);
VolunteerClassLinkService::forgetTeacherRoles(77);
Assert::same([78 => 5, 79 => 7], $teacherMemo->getValue(), 'Forgetting one list keeps the other lists');

$teacherMemo->setValue(null, [77 => 3, 78 => 5, 79 => 7]);
$saved = (new ListOption())->setId(77);
$saved->postSave();
Assert::same([78 => 5, 79 => 7], $teacherMemo->getValue(), 'Saving a list option clears only its role list');

$teacherMemo->setValue(null, [77 => 3, 78 => 5, 79 => 7]);
$moved = (new ListOption())->setId(77);
$moved->setId(78)->postSave();
Assert::same([79 => 7], $teacherMemo->getValue(), 'Moving a list option clears the old and new role lists');

$teacherMemo->setValue(null, [77 => 3, 78 => 5, 79 => 7]);
$deleted = (new ListOption())->setId(78);
$deleted->setId(77)->postDelete();
Assert::same([79 => 7], $teacherMemo->getValue(), 'Deleting a moved list option clears the old and new role lists');

$teacherMemo->setValue(null, []);
VolunteerClassLinkService::forgetTeacherRoles();
Assert::same([], $teacherMemo->getValue(), 'Forgetting all lists clears the Teacher role memo');

VolunteerClassLinkService::endTeacherRoleCache();
Assert::same([], $teacherMemo->getValue(), 'Ending the import scope clears the Teacher role memo');
