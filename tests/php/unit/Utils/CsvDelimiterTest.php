<?php

declare(strict_types=1);

use ChurchCRM\Utils\CsvDelimiter;
use League\Csv\Quoting;
use League\Csv\Reader;
use League\Csv\UnavailableStream;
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

$missing = sys_get_temp_dir() . '/churchcrm-missing-csv-' . bin2hex(random_bytes(4)) . '.csv';
$failure = Assert::exception(static fn () => CsvDelimiter::reader($missing), UnavailableStream::class);
Assert::same(UnavailableStream::dueToPathNotFound($missing)->getMessage(), $failure->getMessage());

$mac = "First,Last\rAda,Lovelace\r";
$path = tempnam(sys_get_temp_dir(), 'csv-delimiter-test-');
try {
    file_put_contents($path, $mac);
    $previous = Reader::fromPath($path)->setDelimiter(CsvDelimiter::detectFromPath($path));
    $reader = CsvDelimiter::reader($path);
    $rows = iterator_to_array($reader->getRecords(), false);
    Assert::same(iterator_to_array($previous->getRecords(), false), $rows);
    Assert::count(1, $rows);
    unset($previous, $reader);
} finally {
    unlink($path);
}

$surname = 'Smith\\" Jr';
$note = 'text\\",=1+1,"';
$spreadsheet = Writer::fromString();
$spreadsheet->setEscape('')->setQuoting(Quoting::All);
$spreadsheet->insertOne(['LastName', 'Note']);
$spreadsheet->insertOne([$surname, $note]);
$path = tempnam(sys_get_temp_dir(), 'csv-delimiter-test-');
try {
    file_put_contents($path, str_replace("\n", "\r\n", $spreadsheet->toString()));
    $reader = CsvDelimiter::reader($path)->setHeaderOffset(0);
    Assert::same(['LastName' => $surname, 'Note' => $note], $reader->first());
    unset($reader);
} finally {
    unlink($path);
}

$path = tempnam(sys_get_temp_dir(), 'csv-delimiter-test-');
try {
    file_put_contents($path, "\"LastName\"\n\"Smith\\\" Jr\"\n");
    $reader = CsvDelimiter::reader($path)->setHeaderOffset(0);
    Assert::same($surname, $reader->first()['LastName']);
    unset($reader);
} finally {
    unlink($path);
}

// Multi-chunk streaming check: UTF-8 BOM + CRLF spanning an 8 KiB boundary + >256 rows.
$large = Writer::fromString();
$large->setEscape('')->setQuoting(Quoting::Minimal);
$large->insertOne(['LastName', 'Note']);
for ($i = 0; $i < 300; ++$i) {
    $large->insertOne(['Row' . $i, str_repeat('a', 30)]);
}
$large->insertOne([$surname, $note]);
$path = tempnam(sys_get_temp_dir(), 'csv-delimiter-test-');
try {
    file_put_contents($path, "\xEF\xBB\xBF" . str_replace("\n", "\r\n", $large->toString()));
    $reader = CsvDelimiter::reader($path)->setHeaderOffset(0);
    $last = null;
    foreach ($reader->getRecords() as $record) {
        $last = $record;
    }
    Assert::same(['LastName' => $surname, 'Note' => $note], $last);
    unset($reader);
} finally {
    unlink($path);
}
