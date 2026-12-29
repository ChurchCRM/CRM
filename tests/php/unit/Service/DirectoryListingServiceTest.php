<?php

/**
 * DirectoryListingService: the choice in words, the request shape, who decides about which details,
 * the family a request of family details names, and when a person's home phone or address is their own.
 */

declare(strict_types=1);

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\Family;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\Service\DirectoryListingService;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

SystemURLs::init('', [], APP_ROOT);
SystemConfig::init();

/** A person in an approved family, so the adult rule needs no database. */
final class DirectoryListingTestPerson extends Person
{
    public ?Family $testFamily = null;

    public function getFamily(?\Propel\Runtime\Connection\ConnectionInterface $con = null)
    {
        if ((int) $this->getFamId() === 0) {
            return null;
        }

        return $this->testFamily ??= new Family();
    }
}

$person = static function (int $familyId, int $roleId, int $birthYear = 0): DirectoryListingTestPerson {
    $person = new DirectoryListingTestPerson();
    $person->setFamId($familyId);
    $person->setFmrId($roleId);
    $person->setBirthYear($birthYear);

    return $person;
};

$everything = array_fill_keys(DirectoryListingService::FIELD_ORDER, true);

Assert::same('Listed', DirectoryListingService::describe(['listed' => true, 'show' => $everything]));
Assert::same('Not listed', DirectoryListingService::describe(['listed' => false, 'show' => $everything]));
Assert::same(
    'Listed; hides family home phone, work phone, birthday, wedding date',
    DirectoryListingService::describe(['listed' => true, 'show' => ['wedding' => false, 'birthday' => false, 'workPhone' => false, 'familyHomePhone' => false] + $everything]),
    'hidden details are named in field order'
);

Assert::same([], DirectoryListingService::validated(['listed' => true]), 'show is optional');
Assert::same([], DirectoryListingService::validated([]), 'so is listed: a request carries only what changed');
Assert::same(['email' => false], DirectoryListingService::validated(['show' => ['email' => false], 'familyId' => 7]), 'familyId names the family the form showed');
Assert::same(['birthday' => false, 'wedding' => true], DirectoryListingService::validated(['listed' => false, 'show' => ['birthday' => false, 'wedding' => true]]));

foreach ([
    'listed that is not a boolean' => ['listed' => 1],
    'a familyId that is not a number' => ['familyId' => '7'],
    'the old hide object' => ['listed' => true, 'hide' => ['email' => true]],
    'show that is a list' => ['listed' => true, 'show' => ['address']],
    'show that is a string' => ['listed' => true, 'show' => 'address'],
    'an unknown field' => ['listed' => true, 'show' => ['photo' => false]],
    'the old phone field' => ['listed' => true, 'show' => ['phone' => false]],
    'a value that is not a boolean' => ['listed' => true, 'show' => ['birthday' => 'no']],
] as $input) {
    Assert::exception(static fn (): array => DirectoryListingService::validated($input), InvalidArgumentException::class);
}

// sDirRoleHead = 1, sDirRoleSpouse = 2 by default; 3 is a child.
Assert::true(DirectoryListingService::weddingApplies($person(7, 1)), 'a head of household decides about the wedding date');
Assert::true(DirectoryListingService::weddingApplies($person(7, 2, 1980)), 'so does an adult spouse');
Assert::false(DirectoryListingService::weddingApplies($person(7, 3, 2012)), 'a child does not');
Assert::false(DirectoryListingService::weddingApplies($person(7, 2, (int) date('Y') - 10)), 'a spouse under 18 does not');
Assert::false(DirectoryListingService::weddingApplies($person(0, 1)), 'someone without a family does not');

// The family's addresses and home phone are the head of household's to hide.
Assert::same(
    ['familyAddress', 'familyHomePhone', 'address', 'homePhone', 'cellPhone', 'workPhone', 'email', 'workEmail', 'birthday', 'wedding'],
    DirectoryListingService::fieldsFor($person(7, 1)),
    'a head of household sets every detail'
);
Assert::same(
    ['address', 'homePhone', 'cellPhone', 'workPhone', 'email', 'workEmail', 'birthday', 'wedding'],
    DirectoryListingService::fieldsFor($person(7, 2, 1980)),
    'a spouse sets their own details and the wedding date'
);
Assert::same(
    ['address', 'homePhone', 'cellPhone', 'workPhone', 'email', 'workEmail', 'birthday'],
    DirectoryListingService::fieldsFor($person(7, 3, 2012)),
    'a child sets their own details only'
);
Assert::same(
    ['address', 'homePhone', 'cellPhone', 'workPhone', 'email', 'workEmail', 'birthday'],
    DirectoryListingService::fieldsFor($person(0, 1)),
    'someone without a family has no family details'
);
// The family's addresses, home phone and wedding date name the family the form showed; whether it is
// still the person's, with them at its head or as its spouse, is checked under a lock (Cypress covers it).
foreach (['familyHomePhone', 'familyAddress', 'wedding'] as $householdField) {
    Assert::exception(
        static fn (): array => DirectoryListingService::choose($person(7, 1), ['show' => [$householdField => false]], 1),
        InvalidArgumentException::class,
        'Send familyId, the family whose addresses, home phone or wedding date the form showed.'
    );
}

// A home phone is the person's own only when its digits differ from the family's.
$member = $person(7, 3, 2012);
$member->testFamily = (new Family())->setHomePhone('(306) 408-4342');
$member->setHomePhone('(306)-408-4342');
Assert::same('', DirectoryListingService::ownHomePhone($member), 'the same digits are the family\'s phone');
$member->setHomePhone('(306) 408-0000');
Assert::same('(306) 408-0000', DirectoryListingService::ownHomePhone($member), 'other digits are their own');
$member->setHomePhone('');
Assert::same('', DirectoryListingService::ownHomePhone($member), 'no phone of their own');
$member->testFamily->setHomePhone('');
$member->setHomePhone('Unlisted');
Assert::same('Unlisted', DirectoryListingService::ownHomePhone($member), 'text with no digits is not the family\'s blank phone');
Assert::false(DirectoryListingService::samePhone('n/a', '-'), 'different words with no digits');
Assert::true(DirectoryListingService::samePhone('Call  Alice', 'call alice'), 'the same words with no digits are a copy');
Assert::true(DirectoryListingService::samePhone("Call\u{00A0}Alice", 'call alice'), 'a non-breaking space is a space');
Assert::false(DirectoryListingService::samePhone("\u{00A0}", "\u{00A0}"), 'spacing alone is blank');
Assert::false(DirectoryListingService::samePhone('', ''), 'two blanks');
Assert::false(DirectoryListingService::samePhone('Unlisted', '(306) 408-4342'), 'words beside a number');
$member->testFamily->setHomePhone('Unlisted');
Assert::same('', DirectoryListingService::ownHomePhone($member), 'a copy of the family\'s words is the family\'s phone');

// An address is the person's own only when it differs from the family's.
$member->testFamily->setAddress1('12 Elm St')->setCity('Springfield')->setState('IL')->setZip('62701');
$member->setAddress1('12 elm st')->setCity('Springfield')->setState('IL')->setZip('62701');
Assert::same('', DirectoryListingService::ownAddress($member), 'the family\'s address, whatever the letter case');
$member->setAddress1('99 Oak Ave');
Assert::contains('99 Oak Ave', DirectoryListingService::ownAddress($member), 'another address is their own');

// A stored copy of a value the family hides is what stays hidden when it stops being the family's.
$hiddenFamily = ['HomePhone' => '(306) 408-4342', 'Address1' => '12 Elm St', 'Address2' => '', 'City' => 'Springfield', 'State' => 'IL', 'Zip' => '62701', 'DirectoryHideHomePhone' => 1, 'DirectoryHideAddress' => 1];
$copy = ['HomePhone' => '306.408.4342', 'Address1' => '12  elm st', 'Address2' => null, 'City' => 'SPRINGFIELD', 'State' => 'IL', 'Zip' => '62701'];
Assert::same(['homePhone' => true, 'address' => true], DirectoryListingService::hiddenFamilyCopies($copy, $hiddenFamily), 'the same digits and address, written another way');
Assert::same(['homePhone' => false, 'address' => false], DirectoryListingService::hiddenFamilyCopies($copy, ['DirectoryHideHomePhone' => 0, 'DirectoryHideAddress' => 0] + $hiddenFamily), 'a family that hides nothing');
Assert::same(['homePhone' => false, 'address' => false], DirectoryListingService::hiddenFamilyCopies(['HomePhone' => '(306) 408-0000', 'Address1' => '99 Oak Ave'] + $copy, $hiddenFamily), 'values of their own');
Assert::same(['homePhone' => false, 'address' => false], DirectoryListingService::hiddenFamilyCopies(['HomePhone' => '', 'Address1' => ''] + $copy, $hiddenFamily), 'nothing stored');
$withMailing = ['SecondAddress1' => 'PO Box 77', 'SecondAddress2' => '', 'SecondCity' => 'Springfield', 'SecondState' => 'IL', 'SecondZip' => '62705'] + $hiddenFamily;
$mailingCopy = ['Address1' => 'po box  77', 'Address2' => '', 'City' => 'springfield', 'State' => 'IL', 'Zip' => '62705'] + $copy;
Assert::true(DirectoryListingService::hiddenFamilyCopies($mailingCopy, $withMailing)['address'], 'a copy of the family\'s second address');
Assert::false(DirectoryListingService::hiddenFamilyCopies($mailingCopy, $hiddenFamily)['address'], 'a family without that second address');
$hidesWords = ['HomePhone' => 'Unlisted', 'DirectoryHideHomePhone' => 1] + $hiddenFamily;
Assert::true(DirectoryListingService::hiddenFamilyCopies(['HomePhone' => 'unlisted'] + $copy, $hidesWords)['homePhone'], 'a copy of hidden words stays hidden');
$nbspCopy = ['Address1' => "12\u{00A0}Elm\u{2009}St", 'City' => "\u{00A0}Springfield"] + $copy;
Assert::true(DirectoryListingService::hiddenFamilyCopies($nbspCopy, $hiddenFamily)['address'], 'an address copy with non-breaking spaces stays hidden');
$hidesWordsNbsp = ['HomePhone' => "call\u{00A0}alice", 'DirectoryHideHomePhone' => 1] + $hiddenFamily;
Assert::true(DirectoryListingService::hiddenFamilyCopies(['HomePhone' => 'Call Alice'] + $copy, $hidesWordsNbsp)['homePhone'], 'a copy of hidden words with a non-breaking space stays hidden');
// The same words with the accent typed as its own mark, and the same digits in another script, are one value.
Assert::true(DirectoryListingService::samePhone("Caf\u{00E9}", "cafe\u{0301}"), 'an accent typed as its own mark is the same letter');
Assert::true(DirectoryListingService::samePhone("Stra\u{00DF}e", 'STRASSE'), 'a sharp s and its capital spelling are one word');
Assert::true(DirectoryListingService::samePhone("\u{039F}\u{0394}\u{039F}\u{03A3}", "\u{03BF}\u{03B4}\u{03BF}\u{03C2}"), 'a final sigma and a capital sigma are one letter');
$hidesFolded = ['HomePhone' => "Stra\u{00DF}e"] + $hiddenFamily;
Assert::true(DirectoryListingService::hiddenFamilyCopies(['HomePhone' => 'STRASSE'] + $copy, $hidesFolded)['homePhone'], 'a copy of hidden words in another case spelling stays hidden');
Assert::true(DirectoryListingService::samePhone("\u{0660}\u{0661}\u{0662}-\u{0663}\u{0664}", "\u{0660}\u{0661}\u{0662} \u{0663}\u{0664}"), 'Arabic-Indic digits compare as digits');
Assert::true(DirectoryListingService::samePhone("\u{0665}\u{0665}\u{0665}", '555'), 'Arabic-Indic and ASCII digits of one number match');
Assert::true(DirectoryListingService::samePhone("\u{FF15}\u{FF15}\u{FF15}-0100", '(555) 0100'), 'full-width digits are digits');
Assert::false(DirectoryListingService::samePhone("\u{0665}\u{0665}\u{0665}", '556'), 'different digits in another script differ');
$hidesAccented = ['HomePhone' => "Caf\u{00E9}", 'DirectoryHideHomePhone' => 1] + $hiddenFamily;
Assert::true(DirectoryListingService::hiddenFamilyCopies(['HomePhone' => "cafe\u{0301}"] + $copy, $hidesAccented)['homePhone'], 'a copy of hidden words with a composed accent stays hidden');
$hidesIndic = ['HomePhone' => "\u{0660}\u{0661}\u{0662}-\u{0663}\u{0664}", 'DirectoryHideHomePhone' => 1] + $hiddenFamily;
Assert::true(DirectoryListingService::hiddenFamilyCopies(['HomePhone' => "\u{0660}\u{0661}\u{0662} \u{0663}\u{0664}"] + $copy, $hidesIndic)['homePhone'], 'a copy of a hidden number in Arabic-Indic digits stays hidden');
