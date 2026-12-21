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

$teacherMemo->setValue(null, [77 => 3, 78 => null]);
Assert::same(3, VolunteerClassLinkService::teacherRoleId((new Group())->setRoleListId(77)), 'Remembered Teacher role');
Assert::null(VolunteerClassLinkService::teacherRoleId((new Group())->setRoleListId(78)), 'Remembered missing Teacher role');

foreach ([
    'saving a list option' => static fn () => (new ListOption())->postSave(),
    'deleting a list option' => static fn () => (new ListOption())->postDelete(),
] as $label => $hook) {
    $teacherMemo->setValue(null, [77 => 3]);
    $hook();
    Assert::same([], $teacherMemo->getValue(), $label . ' clears the Teacher role memo');
}
