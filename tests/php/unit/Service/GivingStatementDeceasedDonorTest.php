<?php

declare(strict_types=1);

use ChurchCRM\model\ChurchCRM\Pledge;
use ChurchCRM\Service\GivingStatementService;
use Tester\Assert;

require __DIR__ . '/../../bootstrap.php';

$makeGift = static function (int $id, int $familyId, int $personId): Pledge {
    $pledge = new Pledge();
    $pledge->setId($id);
    $pledge->setFamId($familyId);
    $pledge->setPerId($personId);

    return $pledge;
};

$method = new ReflectionMethod(GivingStatementService::class, 'statementKey');
$method->setAccessible(true);

$recipients = [
    'heads' => [
        10 => [101],
        20 => [201],
    ],
    'deceased' => [
        99 => true,
    ],
];

$giftFamily10 = $makeGift(1, 10, 99);
$giftFamily20 = $makeGift(2, 20, 99);

// Without an explicit donor filter, deceased donor gifts route to each family's living head (or family in both-mode).
Assert::same('person-101', $method->invoke(null, $giftFamily10, GivingStatementService::MODE_INDIVIDUAL, $recipients, 0));
Assert::same('person-201', $method->invoke(null, $giftFamily20, GivingStatementService::MODE_INDIVIDUAL, $recipients, 0));
Assert::same('family-10', $method->invoke(null, $giftFamily10, GivingStatementService::MODE_BOTH, $recipients, 0));
Assert::same('family-20', $method->invoke(null, $giftFamily20, GivingStatementService::MODE_BOTH, $recipients, 0));

// With an explicit deceased donor selected, gifts across families group under that donor's own statement key.
Assert::same('person-99', $method->invoke(null, $giftFamily10, GivingStatementService::MODE_INDIVIDUAL, $recipients, 99));
Assert::same('person-99', $method->invoke(null, $giftFamily20, GivingStatementService::MODE_INDIVIDUAL, $recipients, 99));
Assert::same('person-99', $method->invoke(null, $giftFamily10, GivingStatementService::MODE_BOTH, $recipients, 99));
Assert::same('person-99', $method->invoke(null, $giftFamily20, GivingStatementService::MODE_BOTH, $recipients, 99));
