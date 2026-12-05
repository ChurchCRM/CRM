<?php

namespace ChurchCRM\Service;

use ChurchCRM\model\ChurchCRM\Person2group2roleP2g2rQuery;
use DomainException;
use League\Csv\Reader;
use Propel\Runtime\Connection\ConnectionInterface;

final class GroupRosterImportService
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
            if (!in_array($field, ['Group', 'Person', 'GroupRole'], true) || isset($columns[$field]) ||
                !in_array((string) $header, $csv->getHeader(), true)) {
                throw new DomainException(gettext('Map each import field to one CSV column.'));
            }
            $columns[$field] = $header;
        }
        if (!isset($columns['Group'], $columns['Person'])) {
            throw new DomainException(gettext('Map the group and person columns to continue.'));
        }

        $people = new ImportPersonMatcher($this->connection);
        $entries = [];
        $unmatched = [];
        foreach ($csv->getRecords() as $offset => $record) {
            $line = $offset + 1;
            $value = trim((string) ($record[$columns['Person']] ?? ''));
            $group = trim((string) ($record[$columns['Group']] ?? ''));
            $personId = $value === '' ? null : ($people->byExternalId($value) ?? $people->byName($value));
            if ($personId && !$people->isLiving($personId)) {
                $personId = null;
            }
            if (!$personId && isset($resolutions[$line])) {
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

        $plan = $this->groups->plan($entries);
        $plan['entries'] = $entries;
        $plan['unmatched'] = array_values($unmatched);
        $plan['additions'] = $this->membershipAdditions($plan);
        return $plan;
    }

    private function membershipAdditions(array $plan): array
    {
        $groups = $plan['groups'];
        $personIds = array_values(array_unique(array_column($plan['entries'], 'personId')));
        $groupIds = array_filter(array_column($groups, 'id'));
        $seen = [];
        if ($personIds !== [] && $groupIds !== []) {
            $memberships = Person2group2roleP2g2rQuery::create()
                ->filterByGroupId($groupIds)
                ->filterByPersonId($personIds)
                ->select(['GroupId', 'PersonId'])
                ->find($this->connection);
            foreach ($memberships as $member) {
                $seen['id:' . $member['GroupId']][$member['PersonId']] = true;
            }
        }

        $additions = [];
        foreach ($plan['rows'] as $line => [$key]) {
            $personId = $plan['entries'][$line]['personId'];
            $group = $groups[$key];
            $seenKey = $group['id'] === null ? $key : 'id:' . $group['id'];
            if (!isset($seen[$seenKey][$personId])) {
                $additions[$line] = true;
            }
            $seen[$seenKey][$personId] = true;
        }

        return $additions;
    }

    public function preview(array $plan): array
    {
        $groups = $plan['groups'];
        foreach ($groups as &$group) {
            $group['membershipsAdded'] = 0;
            $group['membershipsSkipped'] = 0;
        }
        unset($group);

        foreach ($plan['rows'] as $line => [$key]) {
            $column = isset($plan['additions'][$line]) ? 'membershipsAdded' : 'membershipsSkipped';
            $groups[$key][$column]++;
        }

        return [
            'groups' => array_values($groups),
            'newGroups' => $plan['newGroups'],
            'unresolved' => $plan['unresolved'],
            'unmatched' => $plan['unmatched'],
        ];
    }

    public function execute(array $plan, int $batchId): array
    {
        $summary = GroupImportService::summary($plan['unresolved']);
        foreach ($plan['rows'] as $line => [$key]) {
            $entry = $plan['entries'][$line];
            $added = $this->groups->add($plan['groups'][$key], $entry['personId'], $entry['role'], $summary, $batchId);
            if ($added !== isset($plan['additions'][$line])) {
                throw new DomainException(gettext('Review the group import preview before importing.'));
            }
        }
        return $summary + ['unmatchedPeopleRows' => array_column($plan['unmatched'], 'line')];
    }
}
