<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\FinancialService;
use Tester\Assert;

require dirname(__DIR__, 3) . '/bootstrap.php';

SystemURLs::init('/churchcrm', [], APP_ROOT);

Assert::same('/churchcrm/finance/payment/abc', FinancialService::viewUrl('abc', 'Payment'), 'a payment opens under /finance/payment');
Assert::same('/churchcrm/finance/pledge/abc', FinancialService::viewUrl('abc', 'Pledge'), 'a pledge opens under /finance/pledge');
Assert::same('/churchcrm/finance/payment/abc/edit', FinancialService::viewUrl('abc', 'Payment', true), 'edit appends /edit');
Assert::same('/churchcrm/finance/pledge/abc', FinancialService::viewUrl('abc', ''), 'an unknown type stays under /finance/pledge');
Assert::same('/churchcrm/finance/payment/CASH%7C1%202', FinancialService::viewUrl('CASH|1 2', 'Payment'), 'the key is encoded as one path segment');
