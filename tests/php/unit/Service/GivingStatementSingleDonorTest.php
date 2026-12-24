<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\Config;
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
Assert::same(GivingStatementService::MODE_INDIVIDUAL, GivingStatementService::statementMode($singleDonor));

$donorWithFamily = GivingStatementService::criteriaFromQuery(['personId' => '42', 'familyId' => '7']);
Assert::same(42, $donorWithFamily['personId']);
Assert::same([7], $donorWithFamily['familyIds']);
Assert::null(GivingStatementService::statementMode($donorWithFamily));
