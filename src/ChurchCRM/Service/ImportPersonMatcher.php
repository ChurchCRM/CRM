<?php

namespace ChurchCRM\Service;

use ChurchCRM\model\ChurchCRM\PersonQuery;
use Propel\Runtime\Connection\ConnectionInterface;

final class ImportPersonMatcher
{
    private array $ids = [];
    private array $names = [];
    private array $people = [];
    private array $savedNames = [];

    public function __construct(ConnectionInterface $connection)
    {
        $people = PersonQuery::create()->select(['Id', 'ExternalId', 'FirstName', 'LastName', 'DateDeceased'])->find($connection);
        foreach ($people as $person) {
            $this->remember($person['Id'], (string) $person['ExternalId'], $person['FirstName'] . ' ' . $person['LastName'], $person['DateDeceased'] === null);
        }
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

    public function remember(int $personId, string $externalId, string $name, bool $living = true): void
    {
        $this->people[$personId] = ['name' => $name, 'living' => $living];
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
