<?php

namespace ChurchCRM\Service;

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\model\ChurchCRM\Config;
use ChurchCRM\model\ChurchCRM\ConfigQuery;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\model\ChurchCRM\Map\PersonTableMap;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;

/**
 * Reads and writes donation envelope numbers.
 *
 * A family number is stored on family_fam.fam_Envelope (0 means none). A person
 * number is stored on person_per.per_Envelope (NULL or 0 means none). Family
 * numbers may still be shared: the Envelope Manager highlights the repeat and
 * saves it. A person's number is different. It has to identify that person, so
 * it cannot match another person or any family. That check runs only while
 * person envelopes are enabled, so an install that never turns them on keeps
 * today's family behavior.
 */
class EnvelopeService
{
    /** Largest value the signed MEDIUMINT envelope columns hold. */
    public const MAX_ENVELOPE = 8388607;

    public static function personEnvelopesEnabled(): bool
    {
        return SystemConfig::getBooleanValue('bUseDonationEnvelopes')
            && SystemConfig::getBooleanValue('bPersonEnvelopeNumbers');
    }

    /**
     * Serializes envelope writes with turning person envelopes on or off.
     * Lock person envelopes first, then donation envelopes, in every caller.
     */
    public static function lockEnvelopeSettings(ConnectionInterface $connection): void
    {
        $turnedOff = Propel::disableInstancePooling();
        try {
            foreach (['bPersonEnvelopeNumbers', 'bUseDonationEnvelopes'] as $name) {
                $row = ConfigQuery::create()->filterByName($name)->lockForUpdate()->findOne($connection);
                if ($row === null) {
                    // The default is stored as no row. Recreating it from this request's cache can turn the setting back on.
                    $row = new Config();
                    $row->setName($name);
                    $row->setValue(self::valueForMissingSetting($name));
                    $row->save($connection);
                    $row = ConfigQuery::create()->filterByName($name)->lockForUpdate()->findOne($connection);
                }
                $item = SystemConfig::getConfigItem($name);
                if ($item !== null && $row !== null) {
                    $item->setDBConfigObject($row);
                }
            }
        } finally {
            if ($turnedOff) {
                Propel::enableInstancePooling();
            }
        }
    }

    public static function valueForMissingSetting(string $name): string
    {
        $item = SystemConfig::getConfigItem($name);

        return $item !== null ? (string) $item->getDefault() : '0';
    }

    /**
     * @param array<int|string, mixed> $submitted
     * @param array<int|string, mixed> $originals
     */
    public static function personChangeWithoutEditRecords(bool $canEdit, array $submitted, array $originals): bool
    {
        if ($canEdit) {
            return false;
        }
        foreach ($submitted as $id => $value) {
            if (!is_string($value) && !is_int($value)) {
                continue;
            }
            $envelope = self::parseEnvelope((string) $value);
            $originalRaw = $originals[$id] ?? $originals[(int) $id] ?? null;
            $original = is_string($originalRaw) || is_int($originalRaw) ? self::parseEnvelope((string) $originalRaw) : null;
            if ($envelope === null || $original === null || $envelope !== $original) {
                return true;
            }
        }

        return false;
    }

    /** @return int|null the number to store, or null when the edit is stale */
    public static function personEnvelopeWrite(int $stored, int $original, int $submitted): ?int
    {
        if ($submitted === $original) {
            return $stored;
        }
        if ($stored !== $original) {
            return null;
        }

        return $submitted;
    }

    /** @param array<int, int> $personEnvelopes */
    public static function personEnvelopeWriteAllowed(bool $enabled, array $personEnvelopes): bool
    {
        return $personEnvelopes === [] || $enabled;
    }

    public static function newPersonEnvelope(bool $enabled, int $submitted): int
    {
        return $enabled && $submitted > 0 ? $submitted : 0;
    }

    public static function shouldGuardPersonEnvelope(bool $writesEnvelope, bool $enabled, int $envelope): bool
    {
        return $writesEnvelope && $enabled && $envelope > 0;
    }

    public static function financeMayAssignEnvelope(bool $financeEnabled): bool
    {
        return $financeEnabled;
    }

    public static function familyEnvelopeForEditor(bool $financeEnabled, int $posted, int $stored): int
    {
        return $financeEnabled ? $posted : $stored;
    }

    /**
     * @param list<int|string> $submittedIds
     * @param list<int|string> $discoveredIds
     *
     * @return list<int>
     */
    public static function orderedHolderLockIds(array $submittedIds, array $discoveredIds): array
    {
        $ids = [];
        foreach ([...$submittedIds, ...$discoveredIds] as $id) {
            if ((int) $id > 0) {
                $ids[(int) $id] = true;
            }
        }
        $ordered = array_keys($ids);
        sort($ordered);

        return $ordered;
    }

    public static function importLocksEnvelopeSettings(bool $financeEnabled, bool $envelopeColumnMapped): bool
    {
        return $financeEnabled && $envelopeColumnMapped;
    }

    public static function demoPersonEnvelopeAfterConflict(?int $wanted, bool $conflict): ?int
    {
        if ($wanted === null || $wanted <= 0 || !$conflict) {
            return $wanted;
        }

        return 0;
    }

    public static function demoFamilyEnvelopeAfterConflict(int $wanted, bool $conflict): int
    {
        return $conflict && $wanted > 0 ? 0 : $wanted;
    }

    public static function demoMayApplyEnvelopeSetting(bool $activating, ?string $conflicts): bool
    {
        return !$activating || $conflicts === null;
    }

    /**
     * @param list<int|string|null> $familyNumbers
     * @param list<int|string|null> $personNumbers
     */
    public static function nextDemoFamilyEnvelope(int $wanted, array $familyNumbers, array $personNumbers, bool $personEnvelopesEnabled): int
    {
        if ($wanted <= 0) {
            return 0;
        }
        $used = self::reservedEnvelopeNumbers($familyNumbers, $personNumbers, $personEnvelopesEnabled);
        $next = $wanted;
        while (isset($used[$next])) {
            $next++;
            if ($next > self::MAX_ENVELOPE) {
                return 0;
            }
        }

        return $next;
    }

    /**
     * @param list<int|string|null> $familyNumbers
     * @param list<int|string|null> $personNumbers
     *
     * @return array<int, true>
     */
    public static function reservedEnvelopeNumbers(array $familyNumbers, array $personNumbers, bool $includePeople): array
    {
        $used = [];
        foreach ($familyNumbers as $number) {
            if ((int) $number > 0) {
                $used[(int) $number] = true;
            }
        }
        if ($includePeople) {
            foreach ($personNumbers as $number) {
                if ((int) $number > 0) {
                    $used[(int) $number] = true;
                }
            }
        }

        return $used;
    }

    /**
     * @param list<int|string|null> $heldByPeople
     */
    public static function demoFamilyEnvelope(int $wanted, array $heldByPeople, bool $personEnvelopesEnabled): int
    {
        if (!$personEnvelopesEnabled || $wanted <= 0) {
            return $wanted;
        }
        foreach ($heldByPeople as $number) {
            if ((int) $number === $wanted) {
                return 0;
            }
        }

        return $wanted;
    }

    /**
     * @param list<int|string|null> $heldNumbers
     */
    public static function demoPersonEnvelope(?int $wanted, array $heldNumbers, bool $personEnvelopesEnabled): ?int
    {
        if (!$personEnvelopesEnabled || $wanted === null || $wanted <= 0) {
            return $wanted;
        }
        foreach ($heldNumbers as $number) {
            if ((int) $number === $wanted) {
                return null;
            }
        }

        return $wanted;
    }

    /** A missing holder is never the same as envelope 0. */
    public static function lockedHolderIsCurrent(bool $exists, ?int $stored, ?int $original): bool
    {
        if (!$exists) {
            return false;
        }
        if ($original === null) {
            return true;
        }

        return (int) ($stored ?? 0) === $original;
    }

    public static function envelopeEditIsStale(int $stored, int $original, int $submitted): bool
    {
        return $submitted !== $original && $stored !== $original;
    }

    /** @param array<string, mixed> $input */
    public static function unpackedEnvelopeForm(array $input): bool
    {
        $payload = $input['envelopePayload'] ?? '';

        return ($input['envelopeForm'] ?? '') === '1' && (!is_string($payload) || $payload === '');
    }

    /**
     * Whether saving this switch turns person envelopes on.
     * They are on only while both switches are on. The value uses boolval(),
     * the same reading as SystemConfig::getBooleanValue().
     */
    public static function activatingPersonEnvelopes(string $setting, mixed $value): bool
    {
        if ($setting !== 'bUseDonationEnvelopes' && $setting !== 'bPersonEnvelopeNumbers') {
            return false;
        }
        $donationOn = SystemConfig::getBooleanValue('bUseDonationEnvelopes');
        $personOn = SystemConfig::getBooleanValue('bPersonEnvelopeNumbers');
        if ($donationOn && $personOn) {
            return false;
        }
        if ($setting === 'bUseDonationEnvelopes') {
            $donationOn = boolval($value);
        } else {
            $personOn = boolval($value);
        }

        return $donationOn && $personOn;
    }

    /**
     * Why person envelopes cannot be turned on, or null when every positive
     * number belongs to one person, one family, or only to families.
     * Two families may share a number. A person may not share one with
     * another person or with a family.
     */
    public static function sharedGiverConflicts(): ?string
    {
        $people = [];
        $personRows = PersonQuery::create()
            ->filterByEnvelope(0, Criteria::GREATER_THAN)
            ->orderByLastName()
            ->orderByFirstName()
            ->find();
        foreach ($personRows as $person) {
            $people[(int) $person->getEnvelope()][] = [
                'name' => $person->getFullName(),
                'id' => (int) $person->getId(),
            ];
        }
        $families = [];
        $familyRows = FamilyQuery::create()
            ->filterByEnvelope(0, Criteria::GREATER_THAN)
            ->orderByName()
            ->find();
        foreach ($familyRows as $family) {
            $families[(int) $family->getEnvelope()][] = [
                'name' => (string) $family->getName(),
                'id' => (int) $family->getId(),
            ];
        }

        $lines = [];
        $numbers = array_values(array_unique([...array_keys($people), ...array_keys($families)]));
        sort($numbers);
        foreach ($numbers as $number) {
            $personNames = $people[$number] ?? [];
            $familyNames = $families[$number] ?? [];
            if (count($personNames) < 2 && ($personNames === [] || $familyNames === [])) {
                continue;
            }
            $holders = [];
            foreach ($personNames as $holder) {
                $holders[] = sprintf(gettext('%1$s (person #%2$d)'), $holder['name'], $holder['id']);
            }
            foreach ($familyNames as $holder) {
                $holders[] = sprintf(gettext('%1$s (family #%2$d)'), $holder['name'], $holder['id']);
            }
            $lines[] = sprintf(gettext('Envelope #%1$d is shared by %2$s.'), $number, implode(', ', $holders));
        }
        if ($lines === []) {
            return null;
        }
        $shown = array_slice($lines, 0, 8);
        $message = implode(' ', $shown);
        $more = count($lines) - count($shown);
        if ($more > 0) {
            $message .= ' ' . sprintf(gettext('Other shared envelope numbers: %d.'), $more);
        }

        return $message . ' ' . gettext('Clear the extra envelope numbers before assigning envelope numbers to people.');
    }

    /**
     * Families with their stored envelope numbers, ordered by family label.
     * A classification id limits the list to families with at least one member
     * in that classification; 0 lists every family.
     *
     * @return array<int, array{label: string, envelope: int}> keyed by family id
     */
    public static function familyEnvelopes(int $classificationId): array
    {
        $labels = (new PersonService())->getFamilyList(
            SystemConfig::getValue('sDirRoleHead'),
            SystemConfig::getValue('sDirRoleSpouse'),
            $classificationId,
            null,
            true
        );
        if ($labels === []) {
            return [];
        }
        asort($labels);

        $envelopes = [];
        $rows = FamilyQuery::create()
            ->filterById(array_keys($labels))
            ->select(['Id', 'Envelope'])
            ->find();
        foreach ($rows as $row) {
            $envelopes[(int) $row['Id']] = (int) $row['Envelope'];
        }

        $families = [];
        foreach ($labels as $familyId => $label) {
            $families[$familyId] = ['label' => $label, 'envelope' => $envelopes[$familyId] ?? 0];
        }

        return $families;
    }

    /**
     * Living people with their stored envelope numbers, ordered by last name then first name.
     * A classification id limits the list to people in that classification; 0 lists every living person.
     * Deceased people are left out so a bulk assign does not number them.
     *
     * @return array<int, array{label: string, envelope: int}> keyed by person id
     */
    public static function personEnvelopes(int $classificationId): array
    {
        $query = PersonQuery::create()->filterByLiving()->leftJoinWithFamily()->orderByLastName()->orderByFirstName();
        if ($classificationId > 0) {
            $query->filterByClsId($classificationId);
        }

        $people = [];
        foreach ($query->find() as $person) {
            $label = $person->getFullName();
            if ((int) $person->getFamId() > 0) {
                $familyName = (string) ($person->getFamily()?->getName() ?? '');
                if ($familyName !== '') {
                    $label .= ' (' . $familyName . ')';
                }
            }
            $people[(int) $person->getId()] = ['label' => $label, 'envelope' => (int) ($person->getEnvelope() ?? 0)];
        }

        return $people;
    }

    /**
     * The Envelope Manager's name order for the chosen list.
     * `families` is every matching family. `people` is every matching person.
     * `everyone` interleaves both by label.
     *
     * @return list<array{kind: string, id: int, label: string, envelope: int}>
     */
    public static function holderRows(int $classificationId, string $show): array
    {
        $rows = [];
        if ($show !== 'people') {
            foreach (self::familyEnvelopes($classificationId) as $id => $family) {
                $rows[] = ['kind' => 'family', 'id' => (int) $id, 'label' => $family['label'], 'envelope' => $family['envelope']];
            }
        }
        if ($show === 'people' || $show === 'everyone') {
            foreach (self::personEnvelopes($classificationId) as $id => $person) {
                $rows[] = ['kind' => 'person', 'id' => (int) $id, 'label' => $person['label'], 'envelope' => $person['envelope']];
            }
        }
        if ($show === 'everyone') {
            usort($rows, static fn (array $a, array $b): int => strcasecmp($a['label'], $b['label']) ?: ($a['kind'] <=> $b['kind']));
        }

        return $rows;
    }

    /**
     * Parses a typed envelope number. A blank value is 0 (no envelope).
     *
     * @return int|null the number, or null when it is not a whole number from 0 to MAX_ENVELOPE
     */
    public static function parseEnvelope(string $value): ?int
    {
        $value = trim($value);
        if ($value === '') {
            return 0;
        }
        if (preg_match('/^\d{1,9}$/', $value) !== 1) {
            return null;
        }
        $envelope = (int) $value;

        return $envelope <= self::MAX_ENVELOPE ? $envelope : null;
    }

    /**
     * Why these numbers cannot be saved together, while person envelopes are enabled.
     * Family numbers are checked only against people. Two families may still share a number.
     * Pass null for families when this save does not change family envelopes; stored family
     * numbers still block a person from taking one.
     *
     * @param array<int, int>      $personEnvelopes person id => number being saved
     * @param array<int, int>|null $familyEnvelopes family id => number being saved, or null to leave families as stored
     *
     * @return array{people: array<int, string>, families: array<int, string>}
     */
    public static function crossConflicts(array $personEnvelopes, ?array $familyEnvelopes, ?ConnectionInterface $connection = null): array
    {
        $currentRead = $connection !== null && $connection->inTransaction();
        $numbers = [];
        $familyIds = [];
        $personIds = [];
        foreach ($personEnvelopes as $id => $envelope) {
            if ((int) $id > 0) {
                $personIds[(int) $id] = true;
            }
            if ((int) $envelope > 0) {
                $numbers[(int) $envelope] = true;
            }
        }
        if ($familyEnvelopes !== null) {
            foreach ($familyEnvelopes as $id => $envelope) {
                if ((int) $id > 0) {
                    $familyIds[(int) $id] = true;
                }
                if ((int) $envelope > 0) {
                    $numbers[(int) $envelope] = true;
                }
            }
        }
        $numberList = array_keys($numbers);

        $familyNumbers = [];
        $familyQuery = FamilyQuery::create()->select(['Id', 'Envelope']);
        if ($currentRead) {
            // A plain read keeps the transaction snapshot. Lock the holders so this check sees a save that committed after the import began.
            if ($familyIds !== [] && $numberList !== []) {
                $familyQuery->filterById(array_keys($familyIds))->_or()->filterByEnvelope($numberList);
            } elseif ($familyIds !== []) {
                $familyQuery->filterById(array_keys($familyIds));
            } elseif ($numberList !== []) {
                $familyQuery->filterByEnvelope($numberList);
            } else {
                $familyQuery->filterById(0);
            }
            $familyQuery->lockForUpdate();
        }
        foreach ($familyQuery->find($connection) as $row) {
            $familyNumbers[(int) $row['Id']] = (int) $row['Envelope'];
        }
        if ($familyEnvelopes !== null) {
            foreach ($familyEnvelopes as $id => $envelope) {
                $familyNumbers[(int) $id] = (int) $envelope;
            }
        }
        $familyHeld = [];
        foreach ($familyNumbers as $id => $envelope) {
            if ($envelope > 0) {
                $familyHeld[$envelope][] = $id;
            }
        }

        $personNumbers = [];
        $personQuery = PersonQuery::create()->select(['Id', 'Envelope']);
        if ($currentRead) {
            if ($personIds !== [] && $numberList !== []) {
                $personQuery->filterById(array_keys($personIds))->_or()->filterByEnvelope($numberList);
            } elseif ($personIds !== []) {
                $personQuery->filterById(array_keys($personIds));
            } elseif ($numberList !== []) {
                $personQuery->filterByEnvelope($numberList);
            } else {
                $personQuery->filterById(0);
            }
            $personQuery->lockForUpdate();
        }
        foreach ($personQuery->find($connection) as $row) {
            $personNumbers[(int) $row['Id']] = (int) ($row['Envelope'] ?? 0);
        }
        foreach ($personEnvelopes as $id => $envelope) {
            $personNumbers[(int) $id] = (int) $envelope;
        }
        $personHeld = [];
        foreach ($personNumbers as $id => $envelope) {
            if ($id > 0 && $envelope > 0) {
                $personHeld[$envelope][] = $id;
            }
        }

        $people = [];
        foreach ($personEnvelopes as $id => $envelope) {
            $id = (int) $id;
            $envelope = (int) $envelope;
            if ($envelope <= 0) {
                continue;
            }
            if (isset($familyHeld[$envelope])) {
                $people[$id] = sprintf(gettext('Envelope #%d is already assigned to a family. Nothing was saved.'), $envelope);
                continue;
            }
            $others = array_values(array_filter(
                $personHeld[$envelope] ?? [],
                static fn (int $holder): bool => $holder !== $id
            ));
            if ($others !== []) {
                $people[$id] = sprintf(gettext('Envelope #%d is already assigned to another person. Nothing was saved.'), $envelope);
            }
        }

        $families = [];
        if ($familyEnvelopes !== null) {
            foreach ($familyEnvelopes as $id => $envelope) {
                $id = (int) $id;
                $envelope = (int) $envelope;
                if ($envelope > 0 && isset($personHeld[$envelope])) {
                    $families[$id] = sprintf(gettext('Envelope #%d is already assigned to a person. Nothing was saved.'), $envelope);
                }
            }
        }

        return ['people' => $people, 'families' => $families];
    }

    /**
     * Stores the given envelope numbers, writing only the families whose
     * stored number differs.
     *
     * @param array<int, int> $envelopes envelope number keyed by family id
     *
     * @return int number of families updated
     */
    public static function saveChanged(array $envelopes, ?ConnectionInterface $connection = null): int
    {
        if ($envelopes === []) {
            return 0;
        }

        // The manager already loaded these families. Pooling would hand back that
        // copy and a number changed by another editor would look unchanged.
        $turnedOff = Propel::disableInstancePooling();
        try {
            $updated = 0;
            foreach (FamilyQuery::create()->filterById(array_keys($envelopes))->find($connection) as $family) {
                $envelope = $envelopes[(int) $family->getId()];
                if ((int) $family->getEnvelope() !== $envelope) {
                    $family->setEnvelope($envelope);
                    $family->save($connection);
                    $updated++;
                }
            }

            return $updated;
        } finally {
            if ($turnedOff) {
                Propel::enableInstancePooling();
            }
        }
    }

    /**
     * Stores the given person envelope numbers, writing only the people whose stored number differs.
     * NULL and 0 both count as no envelope.
     *
     * @param array<int, int> $envelopes envelope number keyed by person id
     *
     * @return int number of people updated
     */
    public static function saveChangedPeople(array $envelopes, ?ConnectionInterface $connection = null): int
    {
        if ($envelopes === []) {
            return 0;
        }

        $turnedOff = Propel::disableInstancePooling();
        try {
            $updated = 0;
            foreach (PersonQuery::create()->filterById(array_keys($envelopes))->find($connection) as $person) {
                $envelope = $envelopes[(int) $person->getId()];
                if ((int) ($person->getEnvelope() ?? 0) !== $envelope) {
                    $person->setEnvelope($envelope);
                    $person->save($connection);
                    $updated++;
                }
            }

            return $updated;
        } finally {
            if ($turnedOff) {
                Propel::enableInstancePooling();
            }
        }
    }

    /**
     * Checks and writes envelope numbers in one transaction. Row locks cover the
     * holders and the rows being saved, so a second save waits and then reads
     * the first save. Instance pooling is off for that read.
     *
     * @param array<int, int>      $personEnvelopes
     * @param array<int, int>|null $familyEnvelopes null leaves family numbers unchanged
     *
     * @return array{updated: int, conflicts: array{people: array<int, string>, families: array<int, string>}}
     */
    public static function commitAssignments(array $personEnvelopes, ?array $familyEnvelopes, bool $check, array $personOriginals = [], array $familyOriginals = []): array
    {
        $connection = Propel::getWriteConnection(PersonTableMap::DATABASE_NAME);
        $turnedOff = Propel::disableInstancePooling();
        $connection->beginTransaction();
        try {
            self::lockEnvelopeSettings($connection);
            if (!self::personEnvelopeWriteAllowed(self::personEnvelopesEnabled(), $personEnvelopes)) {
                throw new \InvalidArgumentException(gettext('Person envelope numbers were turned off. Reload the page. Nothing was saved.'));
            }
            $check = $check || self::personEnvelopesEnabled();
            self::lockHolders($personEnvelopes, $familyEnvelopes, $connection);
            self::rejectStaleRows($personEnvelopes, $familyEnvelopes, $personOriginals, $familyOriginals, $connection);
            $conflicts = $check
                ? self::crossConflicts($personEnvelopes, $familyEnvelopes, $connection)
                : ['people' => [], 'families' => []];
            if ($conflicts['people'] !== [] || $conflicts['families'] !== []) {
                $connection->rollBack();

                return ['updated' => 0, 'conflicts' => $conflicts];
            }
            $updated = ($familyEnvelopes === null ? 0 : self::saveChanged($familyEnvelopes, $connection))
                + self::saveChangedPeople($personEnvelopes, $connection);
            $connection->commit();

            return ['updated' => $updated, 'conflicts' => $conflicts];
        } catch (\Throwable $e) {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }
            throw $e;
        } finally {
            if ($turnedOff) {
                Propel::enableInstancePooling();
            }
        }
    }

    /**
     * @param array<int, int> $personOriginals
     * @param array<int, int> $familyOriginals
     */
    /**
     * @param array<int, int>      $personEnvelopes
     * @param array<int, int>|null $familyEnvelopes
     * @param array<int, int>      $personOriginals
     * @param array<int, int>      $familyOriginals
     */
    private static function rejectStaleRows(array $personEnvelopes, ?array $familyEnvelopes, array $personOriginals, array $familyOriginals, ConnectionInterface $connection): void
    {
        $message = gettext('An envelope number on this page changed since it was loaded. Nothing was saved.');
        foreach ($familyEnvelopes ?? [] as $id => $envelope) {
            $row = FamilyQuery::create()->filterById((int) $id)->lockForUpdate()->select(['Id', 'Envelope'])->findOne($connection);
            $original = array_key_exists((int) $id, $familyOriginals) ? (int) $familyOriginals[(int) $id] : null;
            if (!self::lockedHolderIsCurrent($row !== null, $row === null ? null : (int) $row['Envelope'], $original)) {
                throw new \InvalidArgumentException($message);
            }
        }
        foreach ($personEnvelopes as $id => $envelope) {
            $row = PersonQuery::create()->filterById((int) $id)->lockForUpdate()->select(['Id', 'Envelope'])->findOne($connection);
            $original = array_key_exists((int) $id, $personOriginals) ? (int) $personOriginals[(int) $id] : null;
            $stored = $row === null ? null : (int) ($row['Envelope'] ?? 0);
            if (!self::lockedHolderIsCurrent($row !== null, $stored, $original)) {
                throw new \InvalidArgumentException($message);
            }
        }
    }

    /**
     * Locks one person number inside a transaction the caller already opened.
     * Throws when the number cannot be saved.
     */
    public static function guardPerson(int $personId, int $envelope, ConnectionInterface $connection): void
    {
        if ($envelope <= 0 || !$connection->inTransaction()) {
            return;
        }
        self::lockHolders([$personId => $envelope], null, $connection);
        $message = self::crossConflicts([$personId => $envelope], null, $connection)['people'][$personId] ?? null;
        if ($message !== null) {
            throw new \InvalidArgumentException($message);
        }
    }

    /**
     * Locks one family number inside a transaction the caller already opened.
     * Throws when the number cannot be saved.
     */
    public static function guardFamily(int $familyId, int $envelope, ConnectionInterface $connection): void
    {
        if ($envelope <= 0 || !$connection->inTransaction()) {
            return;
        }
        self::lockHolders([], [$familyId => $envelope], $connection);
        $message = self::crossConflicts([], [$familyId => $envelope], $connection)['families'][$familyId] ?? null;
        if ($message !== null) {
            throw new \InvalidArgumentException($message);
        }
    }

    /**
     * Family rows first, then people, each in id order: the same order as a person deletion.
     * Holder ids for the submitted numbers are read before any row lock, then every family
     * and person id is locked in that order. Envelope writers already hold the settings lock.
     *
     * @param array<int, int>      $personEnvelopes
     * @param array<int, int>|null $familyEnvelopes
     */
    private static function lockHolders(array $personEnvelopes, ?array $familyEnvelopes, ConnectionInterface $connection): void
    {
        $numbers = [];
        foreach ($personEnvelopes as $envelope) {
            if ((int) $envelope > 0) {
                $numbers[(int) $envelope] = true;
            }
        }
        $familyIds = [];
        if ($familyEnvelopes !== null) {
            foreach ($familyEnvelopes as $id => $envelope) {
                if ((int) $id > 0) {
                    $familyIds[(int) $id] = true;
                }
                if ((int) $envelope > 0) {
                    $numbers[(int) $envelope] = true;
                }
            }
        }
        $personIds = [];
        foreach ($personEnvelopes as $id => $envelope) {
            if ((int) $id > 0) {
                $personIds[(int) $id] = true;
            }
        }
        $numberList = array_keys($numbers);
        sort($numberList);
        $discoveredFamilyIds = [];
        $discoveredPersonIds = [];
        if ($numberList !== []) {
            foreach (FamilyQuery::create()->filterByEnvelope($numberList)->select(['Id'])->find($connection) as $id) {
                $discoveredFamilyIds[] = (int) $id;
            }
            foreach (PersonQuery::create()->filterByEnvelope($numberList)->select(['Id'])->find($connection) as $id) {
                $discoveredPersonIds[] = (int) $id;
            }
        }
        $familyLockIds = self::orderedHolderLockIds(array_keys($familyIds), $discoveredFamilyIds);
        $personLockIds = self::orderedHolderLockIds(array_keys($personIds), $discoveredPersonIds);
        if ($familyLockIds !== []) {
            FamilyQuery::create()->filterById($familyLockIds, Criteria::IN)->orderById()->lockForUpdate()->select(['Id'])->find($connection);
        }
        if ($personLockIds !== []) {
            PersonQuery::create()->filterById($personLockIds, Criteria::IN)->orderById()->lockForUpdate()->select(['Id'])->find($connection);
        }
    }
}
