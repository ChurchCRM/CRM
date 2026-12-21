<?php

declare(strict_types=1);

use ChurchCRM\Service\GiverSearchService;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

Assert::same(['Jane', 'Doe'], GiverSearchService::nameSearchTokens('Jane Doe'));
Assert::same(['Jose'], GiverSearchService::nameSearchTokens('Jose'), 'an unaccented query is passed through for collation matching');
Assert::same(['José', 'García'], GiverSearchService::nameSearchTokens('José García'));
Assert::same([], GiverSearchService::nameSearchTokens("\f\f"), 'form-feed bytes produce no name tokens');
Assert::same([], GiverSearchService::nameSearchTokens("  \f  "), 'whitespace that leaves no name token produces no name query');
Assert::same([], GiverSearchService::nameSearchTokens("\xC3\x28"), 'invalid UTF-8 produces no name tokens');

Assert::same(15, GiverSearchService::remainingPeopleLimit(0));
Assert::same(13, GiverSearchService::remainingPeopleLimit(2), 'envelope matches kept first reduce the name-search limit');
Assert::same(0, GiverSearchService::remainingPeopleLimit(15));
Assert::same(0, GiverSearchService::remainingPeopleLimit(16));

$source = file_get_contents(dirname(__DIR__, 4) . '/src/ChurchCRM/Service/GiverSearchService.php');
Assert::false(str_contains($source, '->condition('), 'giver name search uses no raw SQL condition fragments');
Assert::false(str_contains($source, 'personNameMatches'), 'accented names are left to the database collation');
Assert::true(str_contains($source, 'filterByFirstName'));
Assert::true(str_contains($source, 'filterByLastName'));
Assert::true(str_contains($source, '->limit($limit)'));
Assert::true(str_contains($source, 'Criteria::NOT_IN'), 'envelope matches are excluded from the name query');
