<?php

namespace ChurchCRM\Service;

use ChurchCRM\model\ChurchCRM\Group;
use ChurchCRM\model\ChurchCRM\GroupQuery;
use ChurchCRM\model\ChurchCRM\ListOptionQuery;
use ChurchCRM\model\ChurchCRM\Person2group2roleP2g2rQuery;
use ChurchCRM\Utils\InputUtils;
use ChurchCRM\Volunteer\Service\VolunteerClassLinkService;
use DomainException;
use Propel\Runtime\Connection\ConnectionInterface;

final class GroupImportService
{
    private const int GROUP_TYPE_LIST = 3;
    private const string LOCK_NAME = 'churchcrm-group-import';

    private readonly GroupService $groupService;
    private array $existing = [];
    private array $roles = [];
    private array $roleNames = [];

    public function __construct(private readonly ConnectionInterface $connection, private readonly ?int $groupType)
    {
        if ($groupType !== null && !isset(self::groupTypes()[$groupType])) {
            throw new DomainException(gettext('Select a valid group type.'));
        }

        $this->groupService = new GroupService();
        foreach (GroupQuery::create()->find($connection) as $group) {
            $this->existing[self::key($group->getName())][] = $group;
        }
    }

    public static function groupTypes(): array
    {
        $types = [];
        foreach (ListOptionQuery::create()->filterById(self::GROUP_TYPE_LIST)->orderByOptionSequence()->find() as $type) {
            $types[$type->getOptionId()] = gettext($type->getOptionName());
        }
        return $types;
    }

    public static function lock(ConnectionInterface $connection): void
    {
        $statement = $connection->prepare('SELECT GET_LOCK(?, 5)');
        $statement->execute([self::LOCK_NAME]);
        if ((int) $statement->fetchColumn() !== 1) {
            throw new DomainException(gettext('Another import is running. Please try again.'));
        }
    }

    public static function unlock(ConnectionInterface $connection): void
    {
        $statement = $connection->prepare('SELECT RELEASE_LOCK(?)');
        $statement->execute([self::LOCK_NAME]);
    }

    /**
     * @param array<int, true> $diagnosticOnly Rows whose groups need validation but must not be planned for import.
     */
    public function plan(iterable $entries, array $diagnosticOnly = []): array
    {
        $groups = [];
        $rows = [];
        $unresolved = [];
        $unresolvedDetails = [];
        foreach ($entries as $line => $entry) {
            $seen = [];
            foreach ($entry['groups'] as $rawName) {
                $name = trim(InputUtils::sanitizeText($rawName));
                $key = self::key($name);
                $matches = $this->existing[$key] ?? [];
                $reason = match (true) {
                    $name === '' => 'blank',
                    !mb_check_encoding($name, 'UTF-8') => 'encoding',
                    mb_strlen($name) > 50 => 'too_long',
                    count($matches) > 1 => 'ambiguous',
                    default => null,
                };
                if ($reason !== null) {
                    $unresolved[$line] = $line;
                    $unresolvedDetails[$line] ??= [
                        'line' => $line,
                        'group' => $name,
                        'reason' => $reason,
                        'message' => match ($reason) {
                            'blank' => gettext('Group name is blank. Enter a group name in the CSV and upload again.'),
                            'encoding' => gettext('Group name has unreadable characters. Save the CSV as UTF-8 and upload again.'),
                            'too_long' => gettext('Group name is longer than 50 characters. Shorten it in the CSV and upload again.'),
                            'ambiguous' => gettext('More than one existing group uses this name. Rename the duplicate group in ChurchCRM or fix the CSV and upload again.'),
                        },
                    ];
                    continue;
                }
                if (isset($diagnosticOnly[$line]) || isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $group = $matches[0] ?? null;
                $groups[$key] ??= [
                    'name' => $group?->getName() ?? $name,
                    'id' => $group?->getId(),
                ];
                $rows[$line][] = $key;
            }
        }

        $newGroups = array_filter($groups, static fn (array $group): bool => $group['id'] === null);
        if ($newGroups !== [] && $this->groupType === null) {
            throw new DomainException(gettext('Select a type for the new groups.'));
        }

        return [
            'groups' => $groups,
            'newGroups' => array_column($newGroups, 'name'),
            'rows' => $rows,
            'unresolved' => array_values($unresolved),
            'unresolvedDetails' => array_values($unresolvedDetails),
            'blocked' => [],
            'blockedTeachers' => [],
        ];
    }

    /**
     * Sorts each planned membership into an addition, a duplicate, or a Teacher
     * row that only Ministries may write, and lists the rows whose role the group
     * does not have, whoever they match, so a new membership gets the default role.
     *
     * @param array<int, array{personId: int, name: string, role: string}> $members keyed by CSV row;
     *        a negative personId stands for a person the file will create
     * @param array<string, mixed> $plan
     */
    public function planMemberships(array $plan, array $members): array
    {
        $personIds = array_values(array_unique(array_column($members, 'personId')));
        $groupIds = array_filter(array_column($plan['groups'], 'id'));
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

        $plan['additions'] = [];
        $plan['unknownRoles'] = [];
        foreach ($plan['rows'] as $line => $keys) {
            ['personId' => $personId, 'name' => $name, 'role' => $role] = $members[$line];
            foreach ($keys as $key) {
                $plannedGroup = $plan['groups'][$key];
                $seenKey = $plannedGroup['id'] === null ? $key : 'id:' . $plannedGroup['id'];
                if (!$this->knowsRole($this->existing[$key][0] ?? null, $role)) {
                    $plan['unknownRoles'][] = ['line' => $line, 'name' => $name, 'group' => $plannedGroup['name'], 'role' => $role];
                }
                if (isset($seen[$seenKey][$personId])) {
                    continue;
                }
                $conflict = $plannedGroup['id'] === null ? null : VolunteerClassLinkService::findTeacherWriteConflict(
                    $plannedGroup['id'],
                    null,
                    $this->roleId($this->existing[$key][0], $role)
                );
                if ($conflict !== null) {
                    $owner = $conflict->getExtra();
                    $plan['blocked'][$line][$key] = true;
                    $plan['blockedTeachers'][] = [
                        'line' => $line,
                        'name' => $name,
                        'group' => $plannedGroup['name'],
                        'ministryName' => $owner['ministryName'],
                        'teamName' => $owner['teamName'],
                    ];
                    continue;
                }
                $plan['additions'][$line][$key] = true;
                $seen[$seenKey][$personId] = true;
            }
        }

        return $plan;
    }

    /**
     * @param array<string, mixed> $plannedGroup
     */
    public function add(array $plannedGroup, int $personId, string $roleName, array &$summary, int $batchId): bool
    {
        $name = $plannedGroup['name'];
        $key = self::key($name);
        $group = $this->existing[$key][0] ?? null;
        if ($group === null) {
            $group = (new Group())->setName($name)->setType($this->groupType);
            $group->setImportBatchId($batchId)->save($this->connection);
            $this->existing[$key] = [$group];
            $summary['groupsCreated']++;
        }

        $added = $this->groupService->addMembership($group, $personId, $this->roleId($group, $roleName), $this->connection, $batchId);
        $summary[$added ? 'membershipsAdded' : 'membershipsSkipped']++;
        return $added;
    }

    /** Resolve the effective role name that will be assigned for a planned group key and CSV role string. */
    public function effectiveRoleName(string $groupKey, string $roleName): string
    {
        $group = $this->existing[$groupKey][0] ?? null;
        if ($group !== null) {
            $listId = $group->getRoleListId();
            if (!isset($this->roleNames[$listId])) {
                $this->roleNames[$listId] = [];
                foreach (ListOptionQuery::create()->filterById($listId)->orderByOptionSequence()->find($this->connection) as $role) {
                    $this->roleNames[$listId][$role->getOptionId()] = $role->getOptionName();
                }
            }
            return $this->roleNames[$listId][$this->roleId($group, $roleName)] ?? '';
        }
        $newGroup = (new Group())->setType($this->groupType);
        $names = $newGroup->defaultRoleNames();
        foreach ($names as $name) {
            if (self::key($name) === self::key($roleName)) {
                return $name;
            }
        }
        // Matches Group::preInsert(): Sunday School defaults to Student (option 2), others to Member (option 1).
        $defaultIndex = $newGroup->isSundaySchool() ? 1 : 0;
        return $names[$defaultIndex] ?? $names[0] ?? '';
    }

    private function roleId(Group $group, string $roleName): int
    {
        return (int) ($this->roleIds($group)[self::key($roleName)] ?? $group->getDefaultRole());
    }

    /** A blank role means the default role; a group the import creates has its type's starting roles. */
    private function knowsRole(?Group $group, string $roleName): bool
    {
        if (trim($roleName) === '') {
            return true;
        }
        $keys = $group === null
            ? array_map(self::key(...), (new Group())->setType($this->groupType)->defaultRoleNames())
            : array_keys($this->roleIds($group));

        return in_array(self::key($roleName), $keys, true);
    }

    /** @return array<string, int> the group's role option IDs by role name key */
    private function roleIds(Group $group): array
    {
        $listId = $group->getRoleListId();
        if (!isset($this->roles[$listId])) {
            $this->roles[$listId] = [];
            foreach (ListOptionQuery::create()->filterById($listId)->orderByOptionSequence()->find($this->connection) as $role) {
                $this->roles[$listId][self::key($role->getOptionName())] ??= $role->getOptionId();
            }
        }

        return $this->roles[$listId];
    }

    /**
     * @param array<string, mixed> $plan
     */
    public static function summary(array $plan): array
    {
        return [
            'groupsCreated' => 0,
            'membershipsAdded' => 0,
            'membershipsSkipped' => 0,
            'unresolvedGroupRows' => count($plan['unresolved']),
            'blockedTeachers' => $plan['blockedTeachers'],
        ];
    }

    /**
     * @param array<string, mixed> $summary
     */
    public static function skipReasons(array $summary): array
    {
        return [
            'existingMembership' => $summary['membershipsSkipped'],
            'unresolvedGroup' => $summary['unresolvedGroupRows'],
            'teacher' => count($summary['blockedTeachers']),
        ];
    }

    private static function key(string $value): string
    {
        return 'name:' . mb_convert_case(trim($value), MB_CASE_FOLD);
    }
}
