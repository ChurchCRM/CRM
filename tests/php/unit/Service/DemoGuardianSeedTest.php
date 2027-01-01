<?php

declare(strict_types=1);

use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

$raw = file_get_contents(APP_ROOT . '/admin/demo/people.json');
Assert::type('string', $raw);
$data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

$familiesById = [];
foreach ($data['families'] as $family) {
    $familiesById[$family['externalId']] = $family;
}

// F-00004 (Williams): non-parent adult grandparent Evelyn (familyRole 4) is flagged as guardian,
// while parent Carol (familyRole 1) is not flagged.
Assert::true(isset($familiesById['F-00004']));
$williamsByExtId = [];
foreach ($familiesById['F-00004']['members'] as $member) {
    $williamsByExtId[$member['externalId']] = $member;
}
Assert::true(isset($williamsByExtId['P-00248']));
Assert::same('Evelyn', $williamsByExtId['P-00248']['firstName']);
Assert::same(4, $williamsByExtId['P-00248']['familyRole']);
Assert::true($williamsByExtId['P-00248']['isGuardian'] === true);
Assert::true(empty($williamsByExtId['P-00012']['isGuardian']));

// Verify external IDs are unique across both families[].members and individuals[].
$seenIds = [];
foreach ($data['families'] as $family) {
    foreach ($family['members'] ?? [] as $member) {
        $id = $member['externalId'] ?? '';
        Assert::false(isset($seenIds[$id]), "Duplicate externalId: $id");
        $seenIds[$id] = true;
    }
}
foreach ($data['individuals'] ?? [] as $individual) {
    $id = $individual['externalId'] ?? '';
    Assert::false(isset($seenIds[$id]), "Duplicate externalId: $id");
    $seenIds[$id] = true;
}

// F-00007 (Baker): plain family with children and no guardians flagged.
Assert::true(isset($familiesById['F-00007']));
foreach ($familiesById['F-00007']['members'] as $member) {
    Assert::true(empty($member['isGuardian']));
}
