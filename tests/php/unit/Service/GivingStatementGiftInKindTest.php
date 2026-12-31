<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\Config;
use ChurchCRM\model\ChurchCRM\Family;
use ChurchCRM\model\ChurchCRM\Pledge;
use ChurchCRM\Service\GivingStatementService;
use Tester\Assert;

require __DIR__ . '/../../bootstrap.php';

SystemURLs::init('', '', dirname(__DIR__, 4) . '/src');

$configs = [];
foreach ([
    'sThousandsSeparator' => ',',
    'sDecimalSeparator' => '.',
    'sCurrency' => '$',
    'sCurrencyPosition' => 'before',
    'sDefaultCountry' => 'Canada',
] as $name => $value) {
    $row = new Config();
    $row->setName($name);
    $row->setValue($value);
    $configs[] = $row;
}
SystemConfig::init($configs, false);

$family = new Family();
$family->setId(1);
$family->setName('Hart');
$family->setAddress1('12 Elm Street');
$family->setCity('Ottawa');
$family->setState('ON');
$family->setZip('K1A 0B1');
$family->setCountry('Canada');
$family->setDateDeactivated(null);

$payment = static function (int $id, string $amount, string $method, string $comment = '') use ($family): Pledge {
    $pledge = new Pledge();
    $pledge->setId($id);
    $pledge->setGroupKey($method . '-' . $id);
    $pledge->setAmount($amount);
    $pledge->setNonDeductible('0.00');
    $pledge->setMethod($method);
    $pledge->setComment($comment);
    $pledge->setDate('2025-03-01');
    $pledge->setFamId(1);
    $pledge->setFamily($family);

    return $pledge;
};

$cash = $payment(1, '50.00', 'CASH');
$inKind = $payment(2, '300.00', Pledge::METHOD_GIFT_IN_KIND, 'Upright piano');

Assert::true($inKind->isGiftInKind());
Assert::false($cash->isGiftInKind());

$summary = GivingStatementService::summary(['family-1' => [$cash, $inKind]]);
Assert::contains('50.00', $summary['total'], 'A gift in kind is in no statement total');
Assert::contains('50.00', $summary['recipients'][0]['total'], 'nor in the recipient total');
Assert::same(2, $summary['gifts'], 'It is still one of the run\'s payments');
Assert::same(1, $summary['giftsInKind']['gifts']);
Assert::contains('300.00', $summary['giftsInKind']['estimate'], "The run reports the giver's estimate apart");
Assert::contains('350.00', $summary['csvTotal'], 'The CSV carries the estimate, so its total does too');

$hold = 'Gift of property: official receipts for gifts in kind are not supported yet.';
Assert::contains($hold, GivingStatementService::canadianFamilyProblems($family, [$cash, $inKind], null, []), 'A Canadian receipt is held back for a gift in kind');
Assert::notContains($hold, GivingStatementService::canadianFamilyProblems($family, [$cash], null, []), 'Money alone is not held back');
