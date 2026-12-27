<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\Config;
use ChurchCRM\model\ChurchCRM\Pledge;
use ChurchCRM\Service\GivingStatementService;
use Tester\Assert;

require __DIR__ . '/../../bootstrap.php';

SystemURLs::init('', '', dirname(__DIR__, 4) . '/src');

$period = new Config();
$period->setName('sGivingStatementPeriod');
$period->setValue(GivingStatementService::PERIOD_CALENDAR);
SystemConfig::init([$period], false);

$defaultCriteria = GivingStatementService::criteriaFromQuery([]);
Assert::same(0, $defaultCriteria['personId']);
Assert::null(GivingStatementService::statementMode($defaultCriteria));

$negativeCriteria = GivingStatementService::criteriaFromQuery(['personId' => '-5']);
Assert::same(0, $negativeCriteria['personId']);
Assert::null(GivingStatementService::statementMode($negativeCriteria));

$singleDonor = GivingStatementService::criteriaFromQuery(['personId' => '42']);
Assert::same(42, $singleDonor['personId']);
Assert::same(42, $singleDonor['singleDonorId']);
Assert::same(GivingStatementService::MODE_INDIVIDUAL, GivingStatementService::statementMode($singleDonor));

$donorWithFamily = GivingStatementService::criteriaFromQuery(['personId' => '42', 'familyId' => '7']);
Assert::same(42, $donorWithFamily['personId']);
Assert::same([7], $donorWithFamily['familyIds']);
Assert::same(0, $donorWithFamily['singleDonorId']);
Assert::null(GivingStatementService::statementMode($donorWithFamily));

$giftA = new Pledge();
$giftA->setId(101);
$giftA->setFamId(10);
$giftA->setPerId(42);
$giftB = new Pledge();
$giftB->setId(102);
$giftB->setFamId(20);
$giftB->setPerId(42);
Assert::same(
    [101 => 'family-10', 102 => 'family-20'],
    GivingStatementService::statementKeys([$giftA, $giftB], GivingStatementService::MODE_HOUSEHOLD)
);
