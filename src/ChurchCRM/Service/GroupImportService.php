<?php

namespace ChurchCRM\Service;

use ChurchCRM\model\ChurchCRM\Group;
use ChurchCRM\model\ChurchCRM\GroupQuery;
use ChurchCRM\model\ChurchCRM\ListOptionQuery;
use ChurchCRM\Utils\InputUtils;
use DomainException;
use Propel\Runtime\Connection\ConnectionInterface;

final class GroupImportService
{
    private const GROUP_TYPE_LIST = 3;
    private const LOCK_NAME = 'churchcrm-group-import';

    private GroupService $groupService;
    private array $existing = [];
    private array $roles = [];

    public function __construct(private ConnectionInterface $connection, private ?int $groupType)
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
            $types[$type->getOptionId()] = $type->getOptionName();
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

    public function plan(iterable $entries): array
    {
        $groups = [];
        $rows = [];
        $unresolved = [];
        foreach ($entries as $line => $entry) {
            $seen = [];
            foreach ($entry['groups'] as $rawName) {
                $name = trim(InputUtils::sanitizeText($rawName));
                $key = self::key($name);
                $matches = $this->existing[$key] ?? [];
                if ($name === '' || !mb_check_encoding($name, 'UTF-8') || mb_strlen($name) > 50 || count($matches) > 1) {
                    $unresolved[$line] = $line;
                    continue;
                }
                if (isset($seen[$key])) {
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
        ];
    }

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

        if (!isset($this->roles[$key])) {
            $this->roles[$key] = [];
            foreach (ListOptionQuery::create()->filterById($group->getRoleListId())->orderByOptionSequence()->find($this->connection) as $role) {
                $this->roles[$key][self::key($role->getOptionName())] ??= $role->getOptionId();
            }
        }
        $roleId = $this->roles[$key][self::key($roleName)] ?? $group->getDefaultRole();
        $added = $this->groupService->addMembership($group, $personId, $roleId, $this->connection, $batchId);
        $summary[$added ? 'membershipsAdded' : 'membershipsSkipped']++;
        return $added;
    }

    public static function summary(array $unresolved): array
    {
        return [
            'groupsCreated' => 0,
            'membershipsAdded' => 0,
            'membershipsSkipped' => 0,
            'unresolvedGroupRows' => count($unresolved),
        ];
    }

    private static function key(string $value): string
    {
        return 'name:' . mb_convert_case(trim($value), MB_CASE_FOLD);
    }
}
