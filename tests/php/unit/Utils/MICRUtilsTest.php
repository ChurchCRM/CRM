<?php

declare(strict_types=1);

use ChurchCRM\Utils\MICRUtils;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

$micr = new MICRUtils();

// Check-number-first: o<check>o t<route>t <account>o
$checkFirst = 'o1234ot111000025t123456789o';
Assert::same($micr->CHECKNO_FIRST, $micr->identifyFormat($checkFirst));
Assert::same('111000025', $micr->findRoute($checkFirst), 'check-first routing number');
Assert::same('123456789', $micr->findAccount($checkFirst), 'check-first account number');
Assert::same('1234', $micr->findCheckNo($checkFirst), 'check-first check number');
Assert::same('t111000025t123456789o', $micr->findRouteAndAccount($checkFirst), 'check-first match key unchanged');

// Route-first: t<route>t <account>o <check>
$routeFirst = 't111000025t123456789o1234';
Assert::same($micr->ROUTE_FIRST1, $micr->identifyFormat($routeFirst));
Assert::same('111000025', $micr->findRoute($routeFirst), 'route-first routing number');
Assert::same('123456789', $micr->findAccount($routeFirst), 'route-first account number');
Assert::same('1234', $micr->findCheckNo($routeFirst), 'route-first check number');
Assert::same('t111000025t123456789', $micr->findRouteAndAccount($routeFirst), 'route-first match key unchanged');

// Route-first with the check number in the middle: t<route>t<check>o<account>o
$routeFirst2 = 't111000025t1234o123456789o';
Assert::same($micr->ROUTE_FIRST2, $micr->identifyFormat($routeFirst2));
Assert::same('111000025', $micr->findRoute($routeFirst2), 'route-first-2 routing number');
Assert::same('123456789', $micr->findAccount($routeFirst2), 'route-first-2 account number');
Assert::same('1234', $micr->findCheckNo($routeFirst2), 'route-first-2 check number');
Assert::same('t111000025o123456789o', $micr->findRouteAndAccount($routeFirst2), 'route-first-2 match key unchanged');

// Scanner spacing between the fields is not part of any number.
Assert::same('111000025', $micr->findRoute('o1234o t111000025t 123456789o'));
Assert::same('123456789', $micr->findAccount('o1234o t111000025t 123456789o'));

// No 'o' delimiter: not a recognized scan string, and no numbers are invented.
$malformed = 't111000025t123456789';
Assert::same($micr->NOT_RECOGNIZED, $micr->identifyFormat($malformed));
Assert::same('', $micr->findRoute($malformed));
Assert::same('', $micr->findAccount($malformed));
Assert::same('', $micr->findRouteAndAccount($malformed));
Assert::same('', $micr->findCheckNo($malformed));
