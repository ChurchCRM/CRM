<?php

namespace ChurchCRM\Service;

use ChurchCRM\model\ChurchCRM\PersonQuery;
use Propel\Runtime\Connection\ConnectionInterface;

final class ImportPersonMatcher
{
    private array $ids = [];
    private array $names = [];
    private array $people = [];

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
        return $this->names[mb_convert_case(trim($value), MB_CASE_FOLD)] ?? null;
    }

    public function isLiving(int $personId): bool
    {
        return $this->people[$personId] ?? false;
    }

    public function remember(int $personId, string $externalId, string $name, bool $living = true): void
    {
        $this->people[$personId] = $living;
        if ($externalId !== '') {
            $this->ids[$externalId] = isset($this->ids[$externalId]) ? 0 : $personId;
        }
        $name = mb_convert_case(trim($name), MB_CASE_FOLD);
        if ($name !== '') {
            $this->names[$name] = isset($this->names[$name]) ? 0 : $personId;
        }
    }
}
