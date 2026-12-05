<?php

namespace ChurchCRM\Service;

use ChurchCRM\Utils\InputUtils;
use DomainException;
use League\Csv\Reader;
use Propel\Runtime\Connection\ConnectionInterface;

final class PeopleGroupImportService
{
    public function __construct(private ConnectionInterface $connection, private GroupImportService $groups)
    {
    }

    public function plan(Reader $csv, array $mapping): array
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

        $rows = [];
        $namesWithoutId = [];
        $unresolved = [];
        $hasGroups = false;
        foreach ($csv->getRecords() as $offset => $row) {
            $line = $offset + 1;
            $group = trim((string) ($row[$columns['Group']] ?? ''));
            $hasGroups = $hasGroups || $group !== '';
            $first = InputUtils::sanitizeText(trim((string) ($row[$columns['FirstName']] ?? '')));
            $last = InputUtils::sanitizeText(trim((string) ($row[$columns['LastName']] ?? '')));
            if (empty($first) || empty($last)) {
                if ($group !== '') {
                    $unresolved[] = $line;
                }
                continue;
            }
            $name = $first . ' ' . $last;
            $externalId = isset($columns['ExternalPersonID'])
                ? InputUtils::sanitizeText((string) ($row[$columns['ExternalPersonID']] ?? ''))
                : '';
            if ($externalId === '') {
                $key = ImportPersonMatcher::nameKey($name);
                $namesWithoutId[$key] = ($namesWithoutId[$key] ?? 0) + 1;
            }
            $rows[$line] = ['group' => $group, 'name' => $name, 'externalId' => $externalId];
        }

        $entries = [];
        $personMatches = [];
        $reusedPeople = [];
        $ambiguousPeople = [];
        $newNamesakes = [];
        $people = new ImportPersonMatcher($this->connection);
        foreach ($rows as $line => ['group' => $group, 'name' => $name, 'externalId' => $externalId]) {
            if ($group === '' && $externalId === '' && $people->hasSavedName($name)) {
                $newNamesakes[] = ['line' => $line, 'name' => $name];
            }
        }
        if (!$hasGroups) {
            return $this->groups->plan([]) + compact('personMatches', 'reusedPeople', 'ambiguousPeople', 'newNamesakes');
        }

        foreach ($rows as $line => ['group' => $group, 'name' => $name, 'externalId' => $externalId]) {
            if ($group === '' && $externalId === '') {
                continue;
            }

            $personId = $externalId !== ''
                ? $people->byExternalId($externalId)
                : ($namesWithoutId[ImportPersonMatcher::nameKey($name)] > 1 ? 0 : $people->byName($name));
            if ($personId === 0) {
                // A shared External Person ID is only ambiguous between saved people.
                $inChurchCRM = $externalId !== '' || $people->hasSavedName($name);
                $ambiguousPeople[] = ['line' => $line, 'name' => $name, 'inChurchCRM' => $inChurchCRM];
            }
            if ($personId !== null && !$people->isLiving($personId)) {
                $personId = 0;
            }
            $personMatches[$line] = $personId;

            if ($personId === null) {
                // A negative row number identifies a person the file will create before a database ID exists.
                $people->remember(-$line, $externalId, $name);
            } elseif ($personId !== 0) {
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
            $names = array_filter(array_map('trim', explode(';', InputUtils::sanitizeText($group))), static fn (string $name): bool => $name !== '');
            $entries[$line] = ['groups' => $names === [] ? [''] : $names];
        }

        $plan = $this->groups->plan($entries);
        $plan['unresolved'] = array_merge($plan['unresolved'], $unresolved);
        sort($plan['unresolved']);
        return $plan + compact('personMatches', 'reusedPeople', 'ambiguousPeople', 'newNamesakes');
    }
}
