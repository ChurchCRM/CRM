<?php

declare(strict_types=1);

use ChurchCRM\Utils\InputUtils;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

Assert::same(['a' => 1], InputUtils::validateJson('{"a":1}'), 'a JSON object decodes to an array');
Assert::same([1, 2], InputUtils::validateJson('[1,2]'), 'a JSON array decodes to an array');
Assert::same(['a' => 1], InputUtils::validateJson(['a' => 1]), 'an already-decoded array passes through');

// Malformed JSON must throw, not decode to null: SystemConfig relies on the
// exception to reject a bad json-type setting instead of storing "null".
Assert::exception(
    static fn () => InputUtils::validateJson('{invalid'),
    InvalidArgumentException::class,
);
Assert::exception(
    static fn () => InputUtils::validateJson(''),
    InvalidArgumentException::class,
);
