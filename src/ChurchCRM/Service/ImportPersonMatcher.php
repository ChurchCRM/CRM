<?php

namespace ChurchCRM\Service;

use ChurchCRM\model\ChurchCRM\PersonQuery;
use Propel\Runtime\Connection\ConnectionInterface;

final class ImportPersonMatcher
{
    private array $ids = [];
    private array $names = [];
    private array $people = [];

    private const CONTACT_FIELDS = ['Email', 'WorkEmail', 'HomePhone', 'WorkPhone', 'CellPhone'];

    private array $contacts = [];

    public function __construct(ConnectionInterface $connection, bool $withContacts = false)
    {
        $columns = ['Id', 'ExternalId', 'FirstName', 'LastName', 'DateDeceased'];
        $people = PersonQuery::create()->select($withContacts ? [...$columns, ...self::CONTACT_FIELDS] : $columns)->find($connection);
        foreach ($people as $person) {
            $name = trim((string) $person['FirstName']) . ' ' . trim((string) $person['LastName']);
            $living = $person['DateDeceased'] === null;
            $this->remember($person['Id'], (string) $person['ExternalId'], $name, $living);
            if ($withContacts && $living) {
                foreach (self::contactKeys($person) as $key => $value) {
                    $this->contacts[self::nameKey($name)][$key][$person['Id']] = $value;
                }
            }
        }
    }

    public function duplicateCandidates(array $row): array
    {
        $externalId = $row['ExternalPersonID'] ?? '';
        $externalMatch = $externalId === '' ? null : $this->byExternalId($externalId);
        if ($externalMatch !== null && $this->isLiving($externalMatch)) {
            return [$externalMatch => $externalId];
        }
        if ($externalMatch !== null) {
            return [];
        }

        $name = self::nameKey($row['FirstName'] . ' ' . $row['LastName']);
        $row['CellPhone'] = $row['MobilePhone'] ?? '';
        $matches = [];
        foreach (self::contactKeys($row) as $key => $value) {
            $matches += $this->contacts[$name][$key] ?? [];
        }
        ksort($matches);
        return $matches;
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

    // A null match is missing. A zero match is ambiguous and requires a specific person.
    public function byExternalId(string $value): ?int
    {
        return $this->ids[$value] ?? null;
    }

    public function byName(string $value): ?int
    {
        return $this->names[self::nameKey($value)] ?? null;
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

    public function remember(int $personId, string $externalId, string $name, bool $living = true): void
    {
        $this->people[$personId] = ['name' => $name, 'living' => $living];
        if ($externalId !== '') {
            $this->ids[$externalId] = isset($this->ids[$externalId]) ? 0 : $personId;
        }
        $name = self::nameKey($name);
        if ($name !== '') {
            $this->names[$name] = isset($this->names[$name]) ? 0 : $personId;
        }
    }
}
