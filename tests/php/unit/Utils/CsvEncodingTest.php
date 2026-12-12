<?php

declare(strict_types=1);

use ChurchCRM\Utils\CsvEncoding;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

$utf8 = "First,Last\nJos\u{E9},Mu\u{F1}oz\n";

Assert::same($utf8, CsvEncoding::toUtf8($utf8));
Assert::same($utf8, CsvEncoding::toUtf8("\xEF\xBB\xBF" . $utf8));
Assert::same($utf8, CsvEncoding::toUtf8(mb_convert_encoding($utf8, 'Windows-1252', 'UTF-8')));
Assert::same($utf8, CsvEncoding::toUtf8("\xFF\xFE" . mb_convert_encoding($utf8, 'UTF-16LE', 'UTF-8')));
Assert::same($utf8, CsvEncoding::toUtf8("\xFE\xFF" . mb_convert_encoding($utf8, 'UTF-16BE', 'UTF-8')));

Assert::exception(fn () => CsvEncoding::toUtf8("a,b\n\x00\x01\x02,\x03\n"), InvalidArgumentException::class);
Assert::exception(fn () => CsvEncoding::toUtf8("a,b\n\x81,\x9D\n"), InvalidArgumentException::class);
