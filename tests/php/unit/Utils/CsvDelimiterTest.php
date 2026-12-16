<?php

declare(strict_types=1);

use ChurchCRM\Utils\CsvDelimiter;
use League\Csv\Writer;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

Assert::same(',', CsvDelimiter::detect("First,Last,Address\nAna,Silva,\"Rua 1; apto 2\"\n"));
Assert::same(';', CsvDelimiter::detect("First;Last;Address\nAna;Silva;Rua 1, apto 2\n"));
Assert::same(';', CsvDelimiter::detect("\xEF\xBB\xBF\"Name, full\";Email;Phone\r\nx;y;z\r\n"));
Assert::same("\t", CsvDelimiter::detect("First\tLast\nAna\tSilva\n"));
Assert::same(',', CsvDelimiter::detect("Email\nana@example.com\n"));
Assert::same(',', CsvDelimiter::detect(''));

$path = tempnam(sys_get_temp_dir(), 'csv-delimiter-test-');
try {
    file_put_contents($path, "FirstName;LastName;City\nJos\u{E9};Mu\u{F1}oz;\"S\u{E3}o Paulo; SP\"\n");
    $reader = CsvDelimiter::reader($path)->setHeaderOffset(0);
    Assert::same(['FirstName' => "Jos\u{E9}", 'LastName' => "Mu\u{F1}oz", 'City' => "S\u{E3}o Paulo; SP"], $reader->first());
    unset($reader);
} finally {
    unlink($path);
}

$backslash = 'Smith\\" Jr';
$legacy = Writer::fromString();
$legacy->insertOne(['LastName']);
$legacy->insertOne([$backslash]);
$path = tempnam(sys_get_temp_dir(), 'csv-delimiter-test-');
try {
    file_put_contents($path, $legacy->toString());
    $reader = CsvDelimiter::reader($path)->setHeaderOffset(0);
    Assert::same($backslash, $reader->first()['LastName']);
    unset($reader);
} finally {
    unlink($path);
}
