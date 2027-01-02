<?php

namespace ChurchCRM\Service;

use ChurchCRM\model\ChurchCRM\Family;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Connection\ConnectionInterface;

final class ImportPersonMatcher
{
    private array $ids = [];
    private array $names = [];
    private array $people = [];
    private array $savedNames = [];
    private array $savedNameParts = [];
    private array $savedExternalIdCounts = [];

    private const array CONTACT_FIELDS = ['Email', 'WorkEmail', 'HomePhone', 'WorkPhone', 'CellPhone'];

    private array $contacts = [];

    public function __construct(ConnectionInterface $connection, bool $withContacts = false)
    {
        $columns = ['Id', 'ExternalId', 'FirstName', 'MiddleName', 'LastName', 'DateDeceased'];
        $query = PersonQuery::create();
        if ($withContacts) {
            // An imported member who shares the household's phone keeps none of their own (#13421).
            $query->leftJoinFamily()->withColumn('Family.HomePhone', 'FamilyHomePhone');
        }
        $people = $query->select($withContacts ? [...$columns, ...self::CONTACT_FIELDS, 'FamilyHomePhone'] : $columns)->find($connection);
        foreach ($people as $person) {
            if ($withContacts && trim((string) $person['HomePhone']) === '') {
                $person['HomePhone'] = $person['FamilyHomePhone'];
            }
            $name = trim(trim((string) $person['FirstName']) . ' ' . trim((string) $person['LastName']));
            $living = $person['DateDeceased'] === null;
            $this->savedNameParts[$person['Id']] = [trim((string) $person['FirstName']), trim((string) $person['LastName'])];
            if ((string) $person['ExternalId'] !== '') {
                $externalId = (string) $person['ExternalId'];
                $this->savedExternalIdCounts[$externalId] = ($this->savedExternalIdCounts[$externalId] ?? 0) + 1;
            }
            $this->remember($person['Id'], (string) $person['ExternalId'], $name, $living, (string) $person['MiddleName']);
            if ($withContacts && $living) {
                foreach (self::contactKeys($person) as $key => $value) {
                    $this->contacts[self::nameKey($name)][$key][$person['Id']] = $value;
                }
            }
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    public function duplicateCandidates(array $row): array
    {
        $externalId = $row['ExternalPersonID'] ?? '';
        $externalMatch = $externalId === '' ? null : $this->byExternalId($externalId);
        if ($externalMatch !== null && $this->isLiving($externalMatch)) {
            return [$externalMatch => ['kind' => 'externalId', 'value' => $externalId]];
        }
        if ($externalMatch !== null) {
            return [];
        }

        $name = self::nameKey($row['FirstName'] . ' ' . $row['LastName']);
        $row['CellPhone'] = $row['MobilePhone'] ?? '';
        $matches = [];
        foreach (self::contactKeys($row) as $key => $value) {
            $kind = str_starts_with($key, 'email:') ? 'email' : 'phone';
            foreach (array_keys($this->contacts[$name][$key] ?? []) as $id) {
                $matches[$id] ??= ['kind' => $kind, 'value' => $value];
            }
        }
        ksort($matches);
        return $matches;
    }

    /**
     * @param array<string, list<int>> $peopleBySourceFamily
     * @return array<string, Family>
     */
    public static function familiesForReusedPeople(array $peopleBySourceFamily, ConnectionInterface $connection): array
    {
        if ($peopleBySourceFamily === []) {
            return [];
        }

        $personIds = array_unique(array_merge(...array_values($peopleBySourceFamily)));
        $familyByPerson = [];
        foreach (PersonQuery::create()
            ->filterById($personIds)
            ->filterByDateDeceased(null, Criteria::ISNULL)
            ->select(['Id', 'FamId'])
            ->lockForUpdate()
            ->find($connection) as $person) {
            if ($person['FamId'] > 0) {
                $familyByPerson[$person['Id']] = (int) $person['FamId'];
            }
        }
        if ($familyByPerson === []) {
            return [];
        }

        $families = FamilyQuery::create()
            ->filterById(array_unique($familyByPerson))
            ->filterByDateDeactivated(null, Criteria::ISNULL)
            ->lockForUpdate()
            ->find($connection);
        $activeFamilies = [];
        foreach ($families as $family) {
            $activeFamilies[$family->getId()] = $family;
        }

        $familyIdsBySource = [];
        $sourcesByFamilyId = [];
        foreach ($peopleBySourceFamily as $key => $ids) {
            foreach ($ids as $id) {
                $familyId = $familyByPerson[$id] ?? 0;
                if ($familyId > 0) {
                    $familyIdsBySource[$key][$familyId] = true;
                    $sourcesByFamilyId[$familyId][$key] = true;
                }
            }
        }

        $matchedFamilies = [];
        foreach ($familyIdsBySource as $key => $familyIds) {
            $familyId = array_key_first($familyIds);
            if (count($familyIds) === 1 && count($sourcesByFamilyId[$familyId]) === 1 && isset($activeFamilies[$familyId])) {
                $matchedFamilies[$key] = $activeFamilies[$familyId];
            }
        }
        return $matchedFamilies;
    }

    private static function contactKeys(array $values): array
    {
        $keys = [];
        foreach (self::CONTACT_FIELDS as $field) {
            $value = trim((string) ($values[$field] ?? ''));
            $isEmail = $field === 'Email' || $field === 'WorkEmail';
            $normalized = $isEmail ? mb_strtolower($value) : preg_replace('/[^0-9]/', '', $value);
            if ($normalized !== '') {
                $keys[($isEmail ? 'email:' : 'phone:') . $normalized] = $value;
            }
        }
        return $keys;
    }

    // A blank name cell on a row whose External Person ID matches a saved person keeps that person's name.
    /**
     * @param array<string, mixed> $row
     */
    public function withSavedName(array $row): array
    {
        $personId = $this->byExternalId($row['ExternalPersonID'] ?? '');
        if ($personId === null || !isset($this->savedNameParts[$personId])) {
            return $row;
        }
        [$first, $last] = $this->savedNameParts[$personId];
        $row['FirstName'] = empty($row['FirstName']) ? $first : $row['FirstName'];
        $row['LastName'] = empty($row['LastName']) ? $last : $row['LastName'];
        return $row;
    }

    // A new person needs both names. A row that names a saved person by External Person ID may leave a name cell
    // blank even when the saved record's cell is blank too: that person keeps the name they have.
    /**
     * @param array<string, mixed> $row
     */
    public function lacksName(array $row): bool
    {
        if (!empty($row['FirstName']) && !empty($row['LastName'])) {
            return false;
        }
        $personId = $this->byExternalId($row['ExternalPersonID'] ?? '');
        return $personId === null || !isset($this->savedNameParts[$personId]);
    }

    // A null match is missing. A zero match is ambiguous and requires a specific person.
    public function byExternalId(string $value): ?int
    {
        return $this->ids[$value] ?? null;
    }

    public function byName(string $value): ?int
    {
        return $this->names[self::nameKey($value)] ?? null;
    }

    /**
     * A person written in one cell: "First Last", or "Last, First" with an optional
     * trailing middle name or initial. The middle name never picks between people: it
     * only rules out a person whose saved middle name starts with another letter.
     */
    public function byWrittenName(string $value): ?int
    {
        $personId = $this->byName($value);
        if ($personId !== null || !str_contains($value, ',')) {
            return $personId;
        }

        [$last, $given] = array_map(trim(...), explode(',', $value, 2));
        $given = preg_split('/\s+/u', $given, -1, PREG_SPLIT_NO_EMPTY);
        if ($last === '' || $given === []) {
            return null;
        }
        $personId = $this->byName(implode(' ', $given) . ' ' . $last);
        if ($personId !== null || count($given) < 2) {
            return $personId;
        }

        $middle = array_pop($given);
        $personId = $this->byName(implode(' ', $given) . ' ' . $last);
        if (!$personId) {
            return $personId;
        }
        return $this->middleNameFits($personId, $middle) ? $personId : null;
    }

    private function middleNameFits(int $personId, string $written): bool
    {
        $saved = $this->people[$personId]['middle'] ?? '';
        $initial = static fn (string $name): string => mb_convert_case(mb_substr(trim($name), 0, 1), MB_CASE_FOLD);

        return $saved === '' || $initial($saved) === $initial($written);
    }

    // True when the ID is stored on more than one saved person, so it cannot pick between them.
    public function hasSharedSavedExternalId(string $value): bool
    {
        return ($this->savedExternalIdCounts[$value] ?? 0) > 1;
    }

    public function hasSavedName(string $value): bool
    {
        return isset($this->savedNames[self::nameKey($value)]);
    }

    public static function nameKey(string $value): string
    {
        return mb_convert_case(trim($value), MB_CASE_FOLD);
    }

    public function nameFor(int $personId): string
    {
        return $this->people[$personId]['name'];
    }

    public function isLiving(int $personId): bool
    {
        return $this->people[$personId]['living'] ?? false;
    }

    public function remember(int $personId, string $externalId, string $name, bool $living = true, string $middleName = ''): void
    {
        $this->people[$personId] = ['name' => $name, 'living' => $living, 'middle' => trim($middleName)];
        if ($externalId !== '') {
            $this->ids[$externalId] = isset($this->ids[$externalId]) ? 0 : $personId;
        }
        $name = self::nameKey($name);
        if ($name !== '') {
            $this->names[$name] = isset($this->names[$name]) ? 0 : $personId;
            if ($personId > 0) {
                $this->savedNames[$name] = true;
            }
        }
    }
}
