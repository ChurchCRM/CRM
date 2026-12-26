<?php

declare(strict_types=1);

use ChurchCRM\Service\FinanceImportCsv;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

Assert::exception(
    fn (): array => FinanceImportCsv::read(str_repeat('a', FinanceImportCsv::MAX_BYTES + 1)),
    InvalidArgumentException::class,
    'File size exceeds the server limit of %a%',
);
Assert::exception(
    fn (): array => FinanceImportCsv::read("Name,Amount\nJos\xE9,10\n"),
    InvalidArgumentException::class,
    'This file is not a UTF-8 CSV.%a%',
);
Assert::exception(fn (): array => FinanceImportCsv::read(''), InvalidArgumentException::class, 'Please select a CSV file');
Assert::true(FinanceImportCsv::maxBytes() <= FinanceImportCsv::MAX_BYTES, 'The finance limit never exceeds the importer cap');
