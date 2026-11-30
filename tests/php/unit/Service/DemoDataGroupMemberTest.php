<?php

declare(strict_types=1);

use ChurchCRM\Service\DemoDataService;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

$nameIndex = DemoDataService::personNameIndex([
    10 => ['Donna', 'Williams'],
    11 => ['Robert', 'Hall'],
    12 => ['Robert', 'Hall'],
    13 => ['', 'Nobody'],
]);
$emailMap = ['carol.williams@demo.churchcrm.io' => 7];

Assert::same(['donna williams' => 10, 'robert hall' => null], $nameIndex, 'Shared names are kept but unusable, blank names are dropped');

Assert::same(7, DemoDataService::resolveGroupMember(['email' => ' Carol.Williams@demo.churchcrm.io '], $emailMap, $nameIndex), 'Email match ignores case and spaces');
Assert::same(10, DemoDataService::resolveGroupMember(['firstName' => 'donna', 'lastName' => ' WILLIAMS'], $emailMap, $nameIndex), 'Full name match for a person without an email');
Assert::type('string', DemoDataService::resolveGroupMember(['email' => 'missing@demo.churchcrm.io', 'firstName' => 'Donna', 'lastName' => 'Williams'], $emailMap, $nameIndex), 'An email that does not match never falls back to the name');
Assert::type('string', DemoDataService::resolveGroupMember(['firstName' => 'Robert', 'lastName' => 'Hall'], $emailMap, $nameIndex), 'A shared name is skipped, not guessed');
Assert::type('string', DemoDataService::resolveGroupMember(['firstName' => 'Donna'], $emailMap, $nameIndex), 'A first name alone does not match');
Assert::type('string', DemoDataService::resolveGroupMember(['firstName' => 'Jane', 'lastName' => 'Doe'], $emailMap, $nameIndex), 'An unknown name is reported');
