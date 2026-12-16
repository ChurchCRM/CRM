<?php

namespace ChurchCRM\Service;

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\model\ChurchCRM\Map\PersonTableMap;
use ChurchCRM\model\ChurchCRM\PersonQuery;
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
        $familyNumbers = [];
        foreach (FamilyQuery::create()->select(['Id', 'Envelope'])->find($connection) as $row) {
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
        foreach (PersonQuery::create()->select(['Id', 'Envelope'])->find($connection) as $row) {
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
    }

    /**
     * Runs $work while this database holds the envelope assignment lock, then releases it.
     * The callback receives the locked connection and must commit before it returns:
     * a second save waits here, then reads the first save's committed numbers.
     *
     * @template T
     * @param callable(ConnectionInterface): T $work
     * @return T
     */
    public static function exclusively(callable $work): mixed
    {
        $connection = Propel::getWriteConnection(PersonTableMap::DATABASE_NAME);
        $name = 'churchcrm-envelope-' . substr(sha1((string) $connection->query('SELECT DATABASE()')->fetchColumn()), 0, 40);
        $lock = $connection->prepare('SELECT GET_LOCK(?, 10)');
        $lock->execute([$name]);
        if ((int) $lock->fetchColumn() !== 1) {
            throw new \InvalidArgumentException(gettext('Another envelope update is in progress. Try again.'));
        }
        try {
            return $work($connection);
        } finally {
            $release = $connection->prepare('SELECT RELEASE_LOCK(?)');
            $release->execute([$name]);
        }
    }
}
