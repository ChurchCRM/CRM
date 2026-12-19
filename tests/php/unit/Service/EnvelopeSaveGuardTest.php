<?php

declare(strict_types=1);

use ChurchCRM\Service\EnvelopeService;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

Assert::false(EnvelopeService::lockedHolderIsCurrent(false, null, 0), 'a deleted holder is not envelope 0');
Assert::false(EnvelopeService::lockedHolderIsCurrent(false, 0, 0));
Assert::true(EnvelopeService::lockedHolderIsCurrent(true, 0, 0));
Assert::true(EnvelopeService::lockedHolderIsCurrent(true, null, 0));
Assert::false(EnvelopeService::lockedHolderIsCurrent(true, 8801, 0));
Assert::true(EnvelopeService::lockedHolderIsCurrent(true, 12, null), 'a direct save with no original still requires the holder');

Assert::false(EnvelopeService::envelopeEditIsStale(8801, 8801, 8801), 'an unchanged field keeps a newer assignment');
Assert::false(EnvelopeService::envelopeEditIsStale(8801, 8801, 8802));
Assert::true(EnvelopeService::envelopeEditIsStale(8803, 8801, 8802), 'an intentional edit loses when the stored number moved');
Assert::true(EnvelopeService::envelopeEditIsStale(0, 8801, 0), 'clearing loses when the stored number moved');

Assert::true(EnvelopeService::unpackedEnvelopeForm(['envelopeForm' => '1', 'envelopePayload' => '']));
Assert::true(EnvelopeService::unpackedEnvelopeForm(['envelopeForm' => '1']));
Assert::false(EnvelopeService::unpackedEnvelopeForm(['envelopeForm' => '1', 'envelopePayload' => '{"complete":true,"rows":[]}']));
Assert::false(EnvelopeService::unpackedEnvelopeForm(['envelopes' => ['1' => '12']]), 'a direct save is not the manager form');
