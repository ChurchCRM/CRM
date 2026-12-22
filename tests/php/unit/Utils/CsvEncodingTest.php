<?php

declare(strict_types=1);

use ChurchCRM\Utils\CsvEncoding;
use League\Csv\Reader;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

$utf8 = "First,Last\nJos\u{E9},Mu\u{F1}oz\n";
$path = tempnam(sys_get_temp_dir(), 'csv-encoding-test-');

try {
    foreach ([$utf8, "\xEF\xBB\xBF" . $utf8] as $content) {
        file_put_contents($path, $content);
        CsvEncoding::assertUtf8($path);
        $reader = Reader::fromPath($path, 'r')->setHeaderOffset(0);
        Assert::same(['First' => "Jos\u{E9}", 'Last' => "Mu\u{F1}oz"], $reader->first());
        unset($reader);
    }

    foreach ([mb_convert_encoding($utf8, 'Windows-1252', 'UTF-8'), "\xFF\xFE" . mb_convert_encoding($utf8, 'UTF-16LE', 'UTF-8'), $utf8 . "\0"] as $content) {
        file_put_contents($path, $content);
        $error = Assert::exception(fn () => CsvEncoding::assertUtf8($path), InvalidArgumentException::class);
        Assert::contains('CSV UTF-8 (Comma delimited)', $error->getMessage());
    }
} finally {
    unlink($path);
}
