<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\Config;
use ChurchCRM\Service\GivingStatementService;
use Tester\Assert;

require __DIR__ . '/../../bootstrap.php';

SystemURLs::init('', '', dirname(__DIR__, 4) . '/src');

$setCountry = static function (string $country): void {
    $row = new Config();
    $row->setName('sChurchCountry');
    $row->setValue($country);
    SystemConfig::init([$row], false);
};

$setCountry('');
Assert::same(GivingStatementService::TERMS_US, GivingStatementService::statementTermsSet());

$setCountry('United States');
Assert::same(GivingStatementService::TERMS_US, GivingStatementService::statementTermsSet());

$setCountry('US');
Assert::same(GivingStatementService::TERMS_US, GivingStatementService::statementTermsSet());

// Unrecognized legacy or typo country values keep US disclosures rather than dropping them.
$setCountry('United States of America (legacy)');
Assert::same(GivingStatementService::TERMS_US, GivingStatementService::statementTermsSet());

$setCountry('Unknownland');
Assert::same(GivingStatementService::TERMS_US, GivingStatementService::statementTermsSet());

$setCountry('Canada');
Assert::same(GivingStatementService::TERMS_CANADA, GivingStatementService::statementTermsSet());

$setCountry('CA');
Assert::same(GivingStatementService::TERMS_CANADA, GivingStatementService::statementTermsSet());

$setCountry('United Kingdom');
Assert::same(GivingStatementService::TERMS_OTHER, GivingStatementService::statementTermsSet());

$setCountry('KE');
Assert::same(GivingStatementService::TERMS_OTHER, GivingStatementService::statementTermsSet());
