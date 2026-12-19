<?php

declare(strict_types=1);

use ChurchCRM\Service\EnvelopeService;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

$maria = new PDOException('Record has changed since last read in table person_per');
$maria->errorInfo = ['HY000', 1020, 'Record has changed since last read in table person_per'];
Assert::true(EnvelopeService::recordChangedSinceRead($maria));

$wrapped = new RuntimeException('save failed', 0, $maria);
Assert::true(EnvelopeService::recordChangedSinceRead($wrapped));

$coded = new RuntimeException('changed', 1020);
Assert::true(EnvelopeService::recordChangedSinceRead($coded));

$other = new PDOException('Deadlock found');
$other->errorInfo = ['40001', 1213, 'Deadlock found'];
Assert::false(EnvelopeService::recordChangedSinceRead($other));
Assert::false(EnvelopeService::recordChangedSinceRead(new InvalidArgumentException('Envelope #12 is already assigned to a family. Nothing was saved.')));
