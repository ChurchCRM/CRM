<?php

declare(strict_types=1);

use ChurchCRM\Bootstrapper;
use ChurchCRM\dto\Prerequisite;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\AppIntegrityService;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

SystemURLs::init('', [], APP_ROOT);

// The setup page keys its rows and failed-check report by id, so each id must be unique and must not change with the language.
$checks = array_merge(AppIntegrityService::getApplicationPrerequisites(), AppIntegrityService::getFilesystemPrerequisites());
$ids = array_map(fn (Prerequisite $check): string => $check->getId(), $checks);

Assert::true(count($ids) > 20, 'the PHP, server and folder checks are listed');
Assert::same(count($ids), count(array_unique($ids)), 'no two checks share an id');
foreach ($ids as $id) {
    Assert::match('~^[a-z0-9]+(?:-[a-z0-9]+)*$~', $id, 'ids are fixed ASCII keys');
}
foreach ($checks as $check) {
    Assert::same($check->getId(), $check->jsonSerialize()['Id'], 'the setup response carries the id');
}

// The same checks built in other languages keep their ids in the same order.
$idsIn = fn (string $locale): array => Bootstrapper::inLocale($locale, fn (): array => array_map(
    fn ($check): string => $check->getId(),
    array_merge(AppIntegrityService::getApplicationPrerequisites(), AppIntegrityService::getFilesystemPrerequisites()),
));
foreach (['de_DE', 'fr_FR'] as $locale) {
    Assert::same($ids, $idsIn($locale), "ids in $locale");
}
