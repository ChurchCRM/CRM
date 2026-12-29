<?php

namespace ChurchCRM\Service;

use ChurchCRM\Utils\InputUtils;
use DomainException;
use League\Csv\Reader;
use Propel\Runtime\Connection\ConnectionInterface;

final readonly class PeopleGroupImportService
{
    public function __construct(private ConnectionInterface $connection, private GroupImportService $groups)
    {
    }

    public function plan(Reader $csv, array $mapping, array $contactReview = []): array
    {
        $columns = [];
        foreach ($mapping as $header => $field) {
            if (!in_array($field, ['Group', 'GroupRole', 'FirstName', 'LastName', 'ExternalPersonID'], true)) {
                continue;
            }
            if (isset($columns[$field])) {
                throw new DomainException(gettext('Map each import field to one CSV column.'));
            }
            if (!in_array((string) $header, $csv->getHeader(), true)) {
                throw new DomainException(gettext('Invalid import request'));
            }
            $columns[$field] = $header;
        }
        if (!isset($columns['FirstName'], $columns['LastName'])) {
            throw new DomainException(gettext('Map the first and last name columns before previewing groups.'));
        }

        $people = new ImportPersonMatcher($this->connection);
        $rows = [];
        $namesWithoutId = [];
        $unresolved = [];
        $hasGroups = false;
        foreach ($csv->getRecords() as $offset => $row) {
            $line = $offset + 1;
            $group = trim((string) ($row[$columns['Group']] ?? ''));
            $hasGroups = $hasGroups || $group !== '';
            $externalId = isset($columns['ExternalPersonID'])
                ? InputUtils::sanitizeText((string) ($row[$columns['ExternalPersonID']] ?? ''))
                : '';
            $cells = [
                'FirstName' => InputUtils::sanitizeText(trim((string) ($row[$columns['FirstName']] ?? ''))),
                'LastName' => InputUtils::sanitizeText(trim((string) ($row[$columns['LastName']] ?? ''))),
                'ExternalPersonID' => $externalId,
            ];
            if ($people->lacksName($cells)) {
                if ($group !== '') {
                    $unresolved[] = $line;
                }
                continue;
            }
            ['FirstName' => $first, 'LastName' => $last] = $people->withSavedName($cells);
            $name = trim($first . ' ' . $last);
            if ($externalId === '') {
                $key = ImportPersonMatcher::nameKey($name);
                $namesWithoutId[$key] = ($namesWithoutId[$key] ?? 0) + 1;
            }
            $role = isset($columns['GroupRole']) ? InputUtils::sanitizeText((string) ($row[$columns['GroupRole']] ?? '')) : '';
            $rows[$line] = ['group' => $group, 'name' => $name, 'externalId' => $externalId, 'role' => $role];
        }

        $nameCounts = [];
        foreach ($rows as ['name' => $name]) {
            $key = ImportPersonMatcher::nameKey($name);
            $nameCounts[$key] = ($nameCounts[$key] ?? 0) + 1;
        }

        $entries = [];
        $members = [];
        $personMatches = [];
        $reusedPeople = [];
        $ambiguousPeople = [];
        $newNamesakes = [];
        $repeatedNames = [];
        $firstLineByName = [];
        foreach ($rows as $line => ['group' => $group, 'name' => $name, 'externalId' => $externalId]) {
            if ($group === '' && $externalId === '' && $people->hasSavedName($name)) {
                $newNamesakes[] = ['line' => $line, 'name' => $name];
            }
            if ($externalId === '' && ($namesWithoutId[ImportPersonMatcher::nameKey($name)] ?? 0) > 1) {
                $key = ImportPersonMatcher::nameKey($name);
                $firstLineByName[$key] ??= $line;
            }
        }
        foreach ($rows as $line => ['name' => $name, 'externalId' => $externalId]) {
            $nameKey = ImportPersonMatcher::nameKey($name);
            if ($externalId === '' && ($namesWithoutId[$nameKey] ?? 0) > 1 && !$people->hasSavedName($name) && $line !== $firstLineByName[$nameKey]) {
                $repeatedNames[] = [
                    'line' => $line,
                    'name' => $name,
                    'firstLine' => $firstLineByName[$nameKey],
                ];
            }
        }
        if (!$hasGroups) {
            return $this->groups->plan([]) + compact('personMatches', 'reusedPeople', 'ambiguousPeople', 'newNamesakes', 'repeatedNames');
        }

        foreach ($rows as $line => ['group' => $group, 'name' => $name, 'externalId' => $externalId, 'role' => $role]) {
            if ($group === '' && $externalId === '') {
                continue;
            }

            $nameKey = ImportPersonMatcher::nameKey($name);
            $isRepeatedWithoutId = $externalId === '' && ($namesWithoutId[$nameKey] ?? 0) > 1;
            $existingName = $isRepeatedWithoutId && $people->hasSavedName($name);
            $personId = match (true) {
                isset($contactReview[$line]) => null,
                $externalId !== '' => $people->byExternalId($externalId),
                $isRepeatedWithoutId && $existingName => 0,
                $isRepeatedWithoutId => null,
                default => $people->byName($name),
            };
            if ($personId === 0) {
                // Each condition is reported on its own: one row can repeat a name in
                // the file, match a saved name, and carry a shared saved External
                // Person ID in any combination, and the preview advises on each.
                $existingName = $people->hasSavedName($name);
                $sharedExternalId = $externalId !== '' && $people->hasSharedSavedExternalId($externalId);
                $ambiguousPeople[] = [
                    'line' => $line,
                    'name' => $name,
                    'repeatedName' => ($nameCounts[$nameKey] ?? 0) > 1,
                    'existingName' => $existingName,
                    'sharedExternalId' => $sharedExternalId,
                    // Compatibility for an already-open older import page, which
                    // reads only this flag: true keeps its advice pointed at
                    // ChurchCRM (saved name or shared saved ID), false at the CSV.
                    'inChurchCRM' => $existingName || $sharedExternalId,
                ];
            }
            if ($personId !== null && !$people->isLiving($personId)) {
                $personId = 0;
            }
            $personMatches[$line] = $personId;

            if ($personId === null && !isset($contactReview[$line]) && !$isRepeatedWithoutId) {
                // A negative row number identifies a person the file will create before a database ID exists.
                $people->remember(-$line, $externalId, $name);
            } elseif ($personId !== null && $personId !== 0) {
                $reusedPeople[] = [
                    'line' => $line,
                    'name' => $name,
                    'matchedName' => $people->nameFor($personId),
                    'personId' => $personId > 0 ? $personId : null,
                    'matchedLine' => $personId < 0 ? -$personId : null,
                ];
            }

            if ($group === '') {
                continue;
            }
            if ($personId === 0) {
                $unresolved[] = $line;
                continue;
            }
            $names = array_filter(array_map(trim(...), explode(';', InputUtils::sanitizeText($group))), static fn (string $name): bool => $name !== '');
            $entries[$line] = ['groups' => $names === [] ? [''] : $names];
            $members[$line] = [
                'personId' => $personId ?? -$line,
                'name' => $name,
                'role' => $role,
            ];
        }

        $plan = $this->groups->planMemberships($this->groups->plan($entries), $members);
        // Only the roster commit compares additions; keeping them here would stale the people preview.
        unset($plan['additions']);
        $plan['unresolved'] = array_merge($plan['unresolved'], $unresolved);
        sort($plan['unresolved']);
        return $plan + compact('personMatches', 'reusedPeople', 'ambiguousPeople', 'newNamesakes', 'repeatedNames');
    }
}
