<?php

namespace ChurchCRM\Service;

use DomainException;
use League\Csv\Reader;
use Propel\Runtime\Connection\ConnectionInterface;

final readonly class GroupRosterImportService
{
    private GroupImportService $groups;

    public function __construct(private ConnectionInterface $connection, ?int $groupType)
    {
        $this->groups = new GroupImportService($connection, $groupType);
    }

    public function plan(Reader $csv, array $mapping, array $resolutions): array
    {
        $columns = [];
        foreach ($mapping as $header => $field) {
            if (!in_array($field, ['Group', 'Person', 'FirstName', 'LastName', 'GroupRole'], true) || isset($columns[$field]) ||
                !in_array((string) $header, $csv->getHeader(), true)) {
                throw new DomainException(gettext('Map each import field to one CSV column.'));
            }
            $columns[$field] = $header;
        }
        $hasSplitName = isset($columns['FirstName'], $columns['LastName']);
        if (!isset($columns['Group']) || (!isset($columns['Person']) && !$hasSplitName)) {
            throw new DomainException(gettext('Map the group column and either a person column or both first and last name columns to continue.'));
        }

        $people = new ImportPersonMatcher($this->connection);
        $entries = [];
        $groupEntries = [];
        $unmatched = [];
        foreach ($csv->getRecords() as $offset => $record) {
            $line = $offset + 1;
            $personValue = isset($columns['Person']) ? trim((string) ($record[$columns['Person']] ?? '')) : '';
            $splitName = $hasSplitName
                ? trim(trim((string) ($record[$columns['FirstName']] ?? '')) . ' ' . trim((string) ($record[$columns['LastName']] ?? '')))
                : '';
            $value = $personValue !== '' ? $personValue : $splitName;
            $group = trim((string) ($record[$columns['Group']] ?? ''));
            $groupEntries[$line] = ['groups' => [$group]];
            $personId = match (true) {
                $personValue !== '' => $people->byExternalId($personValue) ?? $people->byWrittenName($personValue),
                $splitName !== '' => $people->byWrittenName($splitName),
                default => null,
            };
            if ($personId && !$people->isLiving($personId)) {
                $personId = null;
            }
            if (isset($resolutions[$line])) {
                $personId = filter_var($resolutions[$line], FILTER_VALIDATE_INT);
                if (!$personId || !$people->isLiving($personId)) {
                    throw new DomainException(gettext('A selected person is unavailable. Choose another person.'));
                }
            }
            if (!$personId) {
                $unmatched[$line] = ['line' => $line, 'person' => $value, 'group' => $group];
                continue;
            }
            $entries[$line] = [
                'groups' => [$group],
                'personId' => $personId,
                'role' => isset($columns['GroupRole']) ? trim((string) ($record[$columns['GroupRole']] ?? '')) : '',
            ];
        }

        $plan = $this->groups->plan($groupEntries, array_fill_keys(array_keys($unmatched), true));
        $plan['entries'] = $entries;
        $plan['unmatched'] = array_values($unmatched);
        $members = [];
        foreach (array_keys($plan['rows']) as $line) {
            ['personId' => $personId, 'role' => $role] = $entries[$line];
            $members[$line] = ['personId' => $personId, 'name' => $people->nameFor($personId), 'role' => $role];
        }
        $plan['memberNames'] = array_map(static fn (array $member): string => $member['name'], $members);
        return $this->groups->planMemberships($plan, $members);
    }

    /**
     * @param array<string, mixed> $plan
     */
    public function preview(array $plan): array
    {
        $groups = $plan['groups'];
        foreach ($groups as &$group) {
            $group['membershipsAdded'] = 0;
            $group['membershipsSkipped'] = 0;
        }
        unset($group);

        $rowPreview = [];
        foreach ($plan['rows'] as $line => [$key]) {
            $entry = $plan['entries'][$line];
            $status = match (true) {
                isset($plan['blocked'][$line][$key]) => 'blocked_teacher',
                isset($plan['additions'][$line][$key]) => 'add',
                default => 'skip_existing',
            };
            if ($status !== 'blocked_teacher') {
                $column = $status === 'add' ? 'membershipsAdded' : 'membershipsSkipped';
                $groups[$key][$column]++;
            }
            $rowPreview[] = [
                'line' => $line,
                'personId' => $entry['personId'],
                'personName' => $plan['memberNames'][$line] ?? '',
                'group' => $groups[$key]['name'],
                'role' => $this->groups->effectiveRoleName($key, $entry['role']),
                'status' => $status,
            ];
        }

        return [
            'groups' => array_values($groups),
            'newGroups' => $plan['newGroups'],
            'unresolved' => $plan['unresolved'],
            'unresolvedDetails' => $plan['unresolvedDetails'] ?? [],
            'rowPreview' => $rowPreview,
            'unmatched' => $plan['unmatched'],
            'blockedTeachers' => $plan['blockedTeachers'],
            'unknownRoles' => $plan['unknownRoles'],
        ];
    }

    /**
     * @param array<string, mixed> $plan
     */
    public function execute(array $plan, int $batchId): array
    {
        $summary = GroupImportService::summary($plan);
        foreach ($plan['rows'] as $line => [$key]) {
            if (isset($plan['blocked'][$line][$key])) {
                continue;
            }
            $entry = $plan['entries'][$line];
            $added = $this->groups->add($plan['groups'][$key], $entry['personId'], $entry['role'], $summary, $batchId);
            if ($added !== isset($plan['additions'][$line][$key])) {
                throw new DomainException(gettext('Review the group import preview before importing.'));
            }
        }
        return $summary + ['unmatchedPeopleRows' => array_column($plan['unmatched'], 'line')];
    }
}
