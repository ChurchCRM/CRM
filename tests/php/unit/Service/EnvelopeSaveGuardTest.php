<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemConfig;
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

$configs = new ReflectionProperty(SystemConfig::class, 'configs');
$configs->setValue(null, [
    'bPersonEnvelopeNumbers' => new class {
        public function getDefault(): string
        {
            return '0';
        }

        public function getValue(): string
        {
            return '1';
        }
    },
]);
Assert::same('0', EnvelopeService::valueForMissingSetting('bPersonEnvelopeNumbers'), 'a deleted setting comes back as its default, not the cached on value');

Assert::true(EnvelopeService::personChangeWithoutEditRecords(false, ['4' => '8802'], ['4' => '8801']));
Assert::false(EnvelopeService::personChangeWithoutEditRecords(false, ['4' => '8801'], ['4' => '8801']));
Assert::false(EnvelopeService::personChangeWithoutEditRecords(true, ['4' => '8802'], ['4' => '8801']));

Assert::same(8803, EnvelopeService::personEnvelopeWrite(8803, 8801, 8801), 'an untouched field keeps the newer stored number');
Assert::same(8802, EnvelopeService::personEnvelopeWrite(8801, 8801, 8802));
Assert::null(EnvelopeService::personEnvelopeWrite(8803, 8801, 8802));
Assert::null(EnvelopeService::personEnvelopeWrite(8803, 8801, 0), 'a clear is stale when the stored number moved');

Assert::false(EnvelopeService::personEnvelopeWriteAllowed(false, [4 => 8801]));
Assert::true(EnvelopeService::personEnvelopeWriteAllowed(false, []));
Assert::true(EnvelopeService::personEnvelopeWriteAllowed(true, [4 => 8801]));

Assert::same(0, EnvelopeService::newPersonEnvelope(false, 8801), 'a new person keeps no envelope after the setting is turned off');
Assert::same(8801, EnvelopeService::newPersonEnvelope(true, 8801));
Assert::same(0, EnvelopeService::newPersonEnvelope(true, 0));

Assert::false(EnvelopeService::shouldGuardPersonEnvelope(false, true, 8801), 'an unchanged envelope field does not recheck a number someone else now holds');
Assert::true(EnvelopeService::shouldGuardPersonEnvelope(true, true, 8801));
Assert::false(EnvelopeService::shouldGuardPersonEnvelope(true, false, 8801));

Assert::true(EnvelopeService::financeMayAssignEnvelope(true));
Assert::false(EnvelopeService::financeMayAssignEnvelope(false), 'envelope assignment requires Finance permission');
Assert::same(345, EnvelopeService::familyEnvelopeForEditor(false, 8801, 345), 'a non-finance editor cannot set a family envelope a person already holds');
Assert::same(8801, EnvelopeService::familyEnvelopeForEditor(true, 8801, 345));
Assert::same(0, EnvelopeService::familyEnvelopeForEditor(false, 8801, 0));

Assert::same([3, 8, 12], EnvelopeService::orderedHolderLockIds([12, 3], [8, 3, 0]), 'family and person lock ids are unique and ascending');
Assert::same([4, 9], EnvelopeService::orderedHolderLockIds([], [9, 4]));
Assert::same([], EnvelopeService::orderedHolderLockIds([0, -1], []));
$lockOrder = [
    'families' => EnvelopeService::orderedHolderLockIds([20], [5]),
    'people' => EnvelopeService::orderedHolderLockIds([7], [2, 7]),
];
Assert::same(['families', 'people'], array_keys($lockOrder), 'holders lock families before people');
Assert::same([5, 20], $lockOrder['families']);
Assert::same([2, 7], $lockOrder['people']);
Assert::true(EnvelopeService::importLocksEnvelopeSettings(true, true));
Assert::false(EnvelopeService::importLocksEnvelopeSettings(true, false), 'an import that maps no envelope column does not lock envelope settings');
Assert::false(EnvelopeService::importLocksEnvelopeSettings(false, true), 'an import that cannot write envelopes does not lock envelope settings');

$reserved = EnvelopeService::reservedEnvelopeNumbers([100, 0, 102], [101, null, 0], true);
Assert::true(isset($reserved[100]) && isset($reserved[101]) && isset($reserved[102]));
Assert::false(isset($reserved[103]));
$familiesOnly = EnvelopeService::reservedEnvelopeNumbers([100], [101], false);
Assert::true(isset($familiesOnly[100]));
Assert::false(isset($familiesOnly[101]), 'person numbers stay free while person envelopes are off');

Assert::same(0, EnvelopeService::demoFamilyEnvelope(1010, [1010, null], true), 'a demo family does not keep a member envelope');
Assert::same(1010, EnvelopeService::demoFamilyEnvelope(1010, [1010], false));
Assert::same(1010, EnvelopeService::demoFamilyEnvelope(1010, [2020], true));
Assert::same(0, EnvelopeService::demoFamilyEnvelopeAfterConflict(1010, true), 'a demo family stays unnumbered when the locked check finds a collision');
Assert::same(1010, EnvelopeService::demoFamilyEnvelopeAfterConflict(1010, false));
Assert::same(0, EnvelopeService::demoFamilyEnvelopeAfterConflict(0, true));
Assert::false(EnvelopeService::demoMayApplyEnvelopeSetting(true, 'Envelope #1010 is shared.'), 'demo settings do not turn person lookup on over conflicting numbers');
Assert::true(EnvelopeService::demoMayApplyEnvelopeSetting(true, null));
Assert::true(EnvelopeService::demoMayApplyEnvelopeSetting(false, 'Envelope #1010 is shared.'));
Assert::same(900003, EnvelopeService::nextDemoFamilyEnvelope(900002, [900002], [], false), 'a resumed Canada family skips a number another family already holds');
Assert::same(900002, EnvelopeService::nextDemoFamilyEnvelope(900002, [900001], [900002], false));
Assert::same(900003, EnvelopeService::nextDemoFamilyEnvelope(900002, [900001], [900002], true));
Assert::same(0, EnvelopeService::nextDemoFamilyEnvelope(EnvelopeService::MAX_ENVELOPE, [EnvelopeService::MAX_ENVELOPE], [], false));
Assert::null(EnvelopeService::demoPersonEnvelope(1010, [1010], true), 'a demo person does not take a family envelope');
Assert::null(EnvelopeService::demoPersonEnvelope(1010, [1010, null], true), 'a demo person skips an envelope another person already holds');
Assert::same(1010, EnvelopeService::demoPersonEnvelope(1010, [1010], false));
Assert::same(1010, EnvelopeService::demoPersonEnvelope(1010, [2020], true));
Assert::same(1010, EnvelopeService::demoPersonEnvelope(1010, [], true));
Assert::same(0, EnvelopeService::demoPersonEnvelopeAfterConflict(1010, true), 'a demo person stays unnumbered when the locked check finds a collision');
Assert::same(1010, EnvelopeService::demoPersonEnvelopeAfterConflict(1010, false));
Assert::null(EnvelopeService::demoPersonEnvelopeAfterConflict(null, true));
