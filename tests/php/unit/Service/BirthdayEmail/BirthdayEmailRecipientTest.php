<?php

declare(strict_types=1);

use ChurchCRM\model\ChurchCRM\Family;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\Service\BirthdayEmailService;
use Tester\Assert;

require dirname(__DIR__, 3) . '/bootstrap.php';

function birthdayPerson(int $id, ?Family $family = null): Person
{
    $person = (new Person())->setId($id)->setFirstName('Ann')->setEmail('ann' . $id . '@example.org');
    if ($family !== null) {
        $person->setFamily($family);
    }

    return $person;
}

$doNotEmail = [4 => true];

Assert::true(BirthdayEmailService::canReceiveBirthdayEmail(birthdayPerson(1, new Family()), $doNotEmail), 'an active person in an active family gets the email');
Assert::true(BirthdayEmailService::canReceiveBirthdayEmail(birthdayPerson(2), $doNotEmail), 'a person without a family gets the email');

Assert::false(BirthdayEmailService::canReceiveBirthdayEmail(birthdayPerson(3)->setDateDeceased('2020-01-01'), $doNotEmail), 'a deceased person is skipped');
Assert::false(BirthdayEmailService::canReceiveBirthdayEmail(birthdayPerson(4), $doNotEmail), 'a person with the Do Not Email property is skipped');
Assert::false(BirthdayEmailService::canReceiveBirthdayEmail(birthdayPerson(5)->setDateDeactivated('2026-01-01'), $doNotEmail), 'a deactivated person is skipped');
Assert::false(BirthdayEmailService::canReceiveBirthdayEmail(birthdayPerson(6, (new Family())->setDateDeactivated('2026-01-01')), $doNotEmail), 'a person in a deactivated family is skipped');
