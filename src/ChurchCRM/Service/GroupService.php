<?php

namespace ChurchCRM\Service;

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\model\ChurchCRM\Group;
use ChurchCRM\model\ChurchCRM\GroupPropMasterQuery;
use ChurchCRM\model\ChurchCRM\GroupQuery;
use ChurchCRM\model\ChurchCRM\ListOption;
use ChurchCRM\model\ChurchCRM\ListOptionQuery;
use ChurchCRM\model\ChurchCRM\Map\GroupTableMap;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\model\ChurchCRM\Person2group2roleP2g2r;
use ChurchCRM\model\ChurchCRM\Person2group2roleP2g2rQuery;
use ChurchCRM\model\ChurchCRM\User;
use ChurchCRM\Utils\InputUtils;
use ChurchCRM\Utils\LoggerUtils;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;

class GroupService
{
    /**
     * Require either global Manage Groups or, for a Sunday School class, Manage Sunday School.
     * Falls through to AuthService::requireUserGroupMembership('bManageGroups') on refusal
     * so callers receive the exact same 401 exception and message as before.
     */
    private function requireGroupManageAccess(int $groupID, ?ConnectionInterface $connection = null): void
    {
        if (AuthService::hasUserGroupMembership('bManageGroups')) {
            return;
        }

        $group = $groupID > 0 ? GroupQuery::create()->findPk($groupID, $connection) : null;
        if ($group !== null) {
            $this->requireGroupManageAccessForGroup($group);

            return;
        }

        AuthService::requireUserGroupMembership('bManageGroups');
    }

    private function requireGroupManageAccessForGroup(Group $group): void
    {
        if (AuthService::hasUserGroupMembership('bManageGroups')) {
            return;
        }

        if ($group->isSundaySchool()) {
            try {
                if (AuthenticationManager::getCurrentUser()->canManageSundaySchool()) {
                    return;
                }
            } catch (\Throwable) {
                // Fall through to the standard bManageGroups refusal.
            }
        }

        AuthService::requireUserGroupMembership('bManageGroups');
    }

    /**
     * Add person to group-specific properties table.
     *
     * @param int $groupID  Group ID
     * @param int $personID Person ID to add to group properties
     */
    private function addPersonToGroupProperties(int $groupID, int $personID, $connection = null): void
    {
        $connection ??= Propel::getConnection();
        $sql = 'INSERT IGNORE INTO groupprop_' . (int)$groupID . ' (per_ID) VALUES (:personId)';
        $stmt = $connection->prepare($sql);
        $stmt->bindValue(':personId', $personID, \PDO::PARAM_INT);
        if (!$stmt->execute()) {
            throw new \RuntimeException('Failed to add person to group properties');
        }
    }

    public function removeUserFromGroup(int $groupID, int $personID, ?ConnectionInterface $connection = null): void
    {
        $this->requireGroupManageAccess($groupID, $connection);
        $connection ??= Propel::getWriteConnection(GroupTableMap::DATABASE_NAME);

        $connection->transaction(function () use ($groupID, $personID, $connection): void {
            // A bulk delete skips the row hooks, so deleting a person is never refused by the volunteer teacher lock.
            Person2group2roleP2g2rQuery::create()
                ->filterByPersonId($personID)
                ->filterByGroupId($groupID)
                ->delete($connection);

            $group = GroupQuery::create()->findPk($groupID, $connection);
            if ($group !== null && $group->getHasSpecialProps()) {
                $statement = $connection->prepare('DELETE FROM groupprop_' . $groupID . ' WHERE per_ID = ?');
                $statement->bindValue(1, $personID, \PDO::PARAM_INT);
                $statement->execute();
            }

            (new CustomFieldService())->clearGroupMemberReferences($groupID, $personID, $connection);
        });
    }

    public function deleteGroup(Group $group, ConnectionInterface $connection): void
    {
        $this->requireGroupManageAccessForGroup($group);
        $groupId = (int) $group->getId();
        Person2group2roleP2g2rQuery::create()->filterByGroupId($groupId)->delete($connection);
        GroupPropMasterQuery::create()->filterByGrpId($groupId)->delete($connection);
        PropertyService::deleteAssignments(PropertyService::CLASS_GROUP, $groupId, $connection);
        $group->delete($connection);

        $roleListId = $group->getRoleListId();
        if ($roleListId >= 10 && !GroupQuery::create()->filterByRoleListId($roleListId)->exists($connection)) {
            ListOptionQuery::create()->filterById($roleListId)->delete($connection);
        }
    }

    /**
     * @param int $iGroupID Group ID to add the user to
     * @param int $iPersonID User ID to add to the group
     * @param int $iRoleID Role ID to set for the person
     */
    public function addUserToGroup(int $iGroupID, int $iPersonID, int $iRoleID): array|false
    {
        $this->requireGroupManageAccess($iGroupID);

        $group = GroupQuery::create()->findOneById($iGroupID);
        if ($group === null) {
            return false;
        }

        // Was a RoleID passed in?
        if ($iRoleID === 0) {
            $iRoleID = $group->getDefaultRole();
        }

        $connection = Propel::getWriteConnection(GroupTableMap::DATABASE_NAME);
        $connection->beginTransaction();

        try {
            $this->addMembership($group, $iPersonID, $iRoleID, $connection);
            $connection->commit();
        } catch (\Throwable $t) {
            $connection->rollBack();

            $logger = LoggerUtils::getAppLogger();
            $logger->warning('Failed to add person to group', [
                'groupId' => $iGroupID,
                'personId' => $iPersonID,
                'roleId' => $iRoleID,
                'error' => $t->getMessage(),
            ]);

            return false;
        }

        return $this->getGroupMembers($iGroupID, $iPersonID);
    }

    public function addMembership(Group $group, int $personId, int $roleId, ConnectionInterface $connection, ?int $batchId = null): bool
    {
        $this->requireGroupManageAccessForGroup($group);

        // Serialize additions for a group before checking its person/group key.
        if (GroupQuery::create()->filterById($group->getId())->select(['Id'])->lockForUpdate()->findOne($connection) === null) {
            throw new \DomainException(gettext('Group not found'));
        }
        $membership = Person2group2roleP2g2rQuery::create()
            ->filterByGroupId($group->getId())
            ->filterByPersonId($personId)
            ->lockForUpdate()
            ->findOne($connection);

        if ($membership === null) {
            (new Person2group2roleP2g2r())
                ->setPersonId($personId)
                ->setGroupId($group->getId())
                ->setRoleId($roleId)
                ->setImportBatchId($batchId)
                ->save($connection);
        }

        if ($group->getHasSpecialProps()) {
            $this->addPersonToGroupProperties($group->getId(), $personId, $connection);
        }

        return $membership === null;
    }

    /**
     * Add a user to a group without performing Auth checks. Intended for trusted imports.
     * Reuses the same internal behavior as addUserToGroup (special props handling).
     */
    public function addUserToGroupInternal(int $iGroupID, int $iPersonID, int $iRoleID): array
    {
        $result = false;
        try {
            $person2group2role = new Person2group2roleP2g2r();
            $person2group2role
                ->setPersonId($iPersonID)
                ->setGroupId($iGroupID)
                ->setRoleId($iRoleID);
            $person2group2role->save();
            $result = true;
        } catch (\Throwable $t) {
            $logger = LoggerUtils::getAppLogger();
            $logger->warning('Failed to add person to group (internal import)', [
                'groupId' => $iGroupID,
                'personId' => $iPersonID,
                'roleId' => $iRoleID,
                'error' => $t->getMessage(),
            ]);
        }

        if ($result) {
            // Check if this group has special properties
            $group = GroupQuery::create()->findOneById($iGroupID);
            if ($group && $group->getHasSpecialProps()) {
                $this->addPersonToGroupProperties($iGroupID, $iPersonID);
            }
        }

        return $this->getGroupMembers($iGroupID, $iPersonID);
    }

    /**
     * @param int $groupID ID of the group
     *
     * @return array representing the roles of the group
     */
    public function getGroupRoles(int $groupID): array
    {
        $group = GroupQuery::create()->findPk($groupID);
        if ($group === null) {
            throw new \Exception('invalid request');
        }

        $groupRoles = [];
        $options = ListOptionQuery::create()
            ->filterById($group->getRoleListId())
            ->orderByOptionSequence()
            ->find();
        foreach ($options as $option) {
            $groupRoles[] = [
                'grp_ID' => $group->getId(),
                'lst_OptionName' => $option->getOptionName(),
                'lst_OptionID' => $option->getOptionId(),
                'lst_OptionSequence' => $option->getOptionSequence(),
            ];
        }

        return $groupRoles;
    }

    public function setGroupRoleOrder(string $groupID, string $groupRoleID, string $groupRoleOrder): void
    {
        $this->requireGroupManageAccess((int) $groupID);
        $group = GroupQuery::create()->findPk((int) $groupID);
        if ($group === null) {
            return;
        }
        $role = ListOptionQuery::create()
            ->filterById($group->getRoleListId())
            ->filterByOptionId((int) $groupRoleID)
            ->findOne();
        if ($role === null) {
            return;
        }
        $role->setOptionSequence((int) $groupRoleOrder);
        $role->save();
    }

    /**
     * Delete one of a group's roles. Role IDs are never renumbered, because memberships and
     * the group's default role hold them; only the display order closes up (#10338).
     * If the deleted role was the default, the first remaining role becomes the default;
     * members who had it move to the default.
     *
     * @return array the remaining roles, as getGroupRoles() returns them
     */
    public function deleteGroupRole(int $groupID, int $groupRoleID): array
    {
        $this->requireGroupManageAccess($groupID);

        $con = Propel::getWriteConnection(GroupTableMap::DATABASE_NAME);
        $con->beginTransaction();
        try {
            // Locking the group serializes deletes on its roles, so two cannot both pass the
            // last-role check below.
            $group = GroupQuery::create()->filterById($groupID)->lockForUpdate()->findOne($con);
            if ($group === null) {
                throw new \InvalidArgumentException('Group not found', 404);
            }
            $roleListId = $group->getRoleListId();
            $roles = fn (): ListOptionQuery => ListOptionQuery::create()->filterById($roleListId);
            $role = $roles()->filterByOptionId($groupRoleID)->findOne($con);
            if ($role === null) {
                throw new \InvalidArgumentException('Group role not found', 404);
            }
            if ($roles()->count($con) <= 1) {
                throw new \InvalidArgumentException('A group must keep at least one role', 400);
            }

            $deletedSequence = $role->getOptionSequence();
            $role->delete($con);

            $laterRoles = $roles()
                ->filterByOptionSequence($deletedSequence, Criteria::GREATER_THAN)
                ->find($con);
            foreach ($laterRoles as $laterRole) {
                $laterRole->setOptionSequence($laterRole->getOptionSequence() - 1);
                $laterRole->save($con);
            }

            if ((int) $group->getDefaultRole() === $groupRoleID) {
                $group->setDefaultRole($roles()->orderByOptionSequence()->findOne($con)->getOptionId());
                $group->save($con);
            }
            Person2group2roleP2g2rQuery::create()
                ->filterByGroupId($groupID)
                ->filterByRoleId($groupRoleID)
                ->update(['RoleId' => (int) $group->getDefaultRole()], $con);

            $con->commit();
        } catch (\Throwable $e) {
            $con->rollBack();
            throw $e;
        }

        return $this->getGroupRoles($groupID);
    }

    public function deleteGroupRoleFromEditor(int $groupID, int $groupRoleID): array
    {
        // The Group Member Roles Editor: administrators, or groups.roles.manage instead of Manage Groups (#13818).
        $user = \ChurchCRM\Authentication\AuthenticationManager::getCurrentUser();
        if (!$user->isAdmin() && !$user->canManageGroupRoles()) {
            throw new \Exception('User is not authorized to access deleteGroupRoleFromEditor', 401);
        }


        $con = Propel::getWriteConnection(GroupTableMap::DATABASE_NAME);
        $con->beginTransaction();
        try {
            // Locking the group serializes deletes on its roles, so two cannot both pass the
            // last-role check below.
            $group = GroupQuery::create()->filterById($groupID)->lockForUpdate()->findOne($con);
            if ($group === null) {
                throw new \InvalidArgumentException('Group not found', 404);
            }
            $roleListId = $group->getRoleListId();
            $roles = fn (): ListOptionQuery => ListOptionQuery::create()->filterById($roleListId);
            $role = $roles()->filterByOptionId($groupRoleID)->findOne($con);
            if ($role === null) {
                throw new \InvalidArgumentException('Group role not found', 404);
            }
            if ($roles()->count($con) <= 1) {
                throw new \InvalidArgumentException('A group must keep at least one role', 400);
            }

            $deletedSequence = $role->getOptionSequence();
            $role->delete($con);

            $laterRoles = $roles()
                ->filterByOptionSequence($deletedSequence, Criteria::GREATER_THAN)
                ->find($con);
            foreach ($laterRoles as $laterRole) {
                $laterRole->setOptionSequence($laterRole->getOptionSequence() - 1);
                $laterRole->save($con);
            }

            if ((int) $group->getDefaultRole() === $groupRoleID) {
                $group->setDefaultRole($roles()->orderByOptionSequence()->findOne($con)->getOptionId());
                $group->save($con);
            }
            Person2group2roleP2g2rQuery::create()
                ->filterByGroupId($groupID)
                ->filterByRoleId($groupRoleID)
                ->update(['RoleId' => (int) $group->getDefaultRole()], $con);

            $con->commit();
        } catch (\Throwable $e) {
            $con->rollBack();
            throw $e;
        }

        return $this->getGroupRoles($groupID);
    }

    public function addGroupRole(string $groupID, string $groupRoleName): array
    {
        $this->requireGroupManageAccess((int) $groupID);
        if ($groupRoleName === '') {
            throw new \Exception('New field name cannot be blank');
        }

        // Sanitize role name to prevent XSS
        $groupRoleName = InputUtils::sanitizeText($groupRoleName);

        // Get the group to find its role list ID
        $group = GroupQuery::create()->findOneById((int)$groupID);
        if ($group === null) {
            throw new \Exception('Group not found');
        }
        
        $listID = $group->getRoleListId();

        // Check for duplicate option name using Propel
        $existingOption = ListOptionQuery::create()
            ->filterById($listID)
            ->filterByOptionName($groupRoleName)
            ->findOne();

        if ($existingOption !== null) {
            throw new \Exception('Field ' . $groupRoleName . ' already exists');
        }

        // Get count of options and max option ID
        $options = ListOptionQuery::create()
            ->filterById($listID)
            ->find();

        $numRows = count($options);
        $newOptionSequence = $numRows + 1;

        // Find max OptionID
        $maxOptionID = 0;
        foreach ($options as $option) {
            if ($option->getOptionId() > $maxOptionID) {
                $maxOptionID = $option->getOptionId();
            }
        }
        $newOptionID = $maxOptionID + 1;

        // Insert into the appropriate options table
        $listOption = new ListOption();
        $listOption
            ->setId($listID)
            ->setOptionId($newOptionID)
            ->setOptionName($groupRoleName)
            ->setOptionSequence($newOptionSequence);
        $listOption->save();

        return [
            'newRole' => [
                'roleID'   => $newOptionID,
                'roleName' => $groupRoleName,
                'sequence' => $newOptionSequence,
            ],
        ];
    }

    public function enableGroupSpecificProperties(string $groupID): void
    {
        $this->requireGroupManageAccess((int) $groupID);
        $groupId = (int) $groupID;
        (new CustomFieldService())->createGroupPropertyTable($groupId);

        $group = GroupQuery::create()->findPk($groupId);
        if ($group !== null) {
            $group->setHasSpecialProps(true);
            $group->save();
        }

        foreach ($this->getGroupMembers((string) $groupId) as $member) {
            $this->addPersonToGroupProperties($groupId, (int) $member['per_ID']);
        }
    }

    public function disableGroupSpecificProperties(string $groupID): void
    {
        $this->requireGroupManageAccess((int) $groupID);
        $groupId = (int) $groupID;
        (new CustomFieldService())->dropGroupPropertyTable($groupId);

        GroupPropMasterQuery::create()->filterByGrpId($groupId)->delete();

        $group = GroupQuery::create()->findPk($groupId);
        if ($group !== null) {
            $group->setHasSpecialProps(false);
            $group->save();
        }
    }

    public function getGroupMemberDetails(int $groupId, User $viewer): array
    {
        $memberships = Person2group2roleP2g2rQuery::create()
            ->filterByGroupId($groupId)
            ->joinWithPerson()
            ->usePersonQuery()
                ->leftJoinWithFamily()
            ->endUse()
            ->find();

        $members = [];
        foreach ($memberships as $membership) {
            $person = $membership->getPerson();
            $member = $membership->toArray();
            $member['Person'] = $person->toArray(includeLazyLoadColumns: false);
            $family = $person->getFamily();
            if ($family !== null) {
                $member['Person']['Family'] = $family->toArray(includeLazyLoadColumns: false);
            }
            $member['Person']['BirthYear'] = $person->getVisibleBirthYear($viewer);
            $member['Person']['Address1'] = $person->getResolvedAddress1();
            $member['Person']['Address2'] = $person->getResolvedAddress2();
            $member['Person']['City'] = $person->getResolvedCity();
            $member['Person']['State'] = $person->getResolvedState();
            $member['Person']['Zip'] = $person->getResolvedZip();
            $member['Person']['Country'] = $person->getResolvedCountry();
            $member['Person']['Address'] = $person->getResolvedAddress();
            $member['Person']['HomePhone'] = $person->getResolvedHomePhone();
            $members[] = $member;
        }

        return $members;
    }

    /**
     * @return array<mixed, array<'displayName'|'groupRole', mixed>>
     */
    public function getGroupMembers(string $groupID, $personID = null): array
    {
        // Use ORM with eager-loading to avoid N+1: one query instead of 1 + N
        $query = Person2group2roleP2g2rQuery::create()
            ->filterByGroupId((int)$groupID)
            ->joinWithPerson();

        if (is_numeric($personID)) {
            $query->filterByPersonId((int)$personID);
        }

        $memberships = $query->find();

        // Batch-load role names using the group's RoleListId (avoids N+1 on ListOption lookups).
        // Person2group2roleP2g2r has no FK to list_lst — the role name is resolved via
        // group_grp.grp_RoleListID (lst_ID) + p2g2r_rle_ID (lst_OptionID).
        $roleNameMap = [];
        if (count($memberships) > 0) {
            $group = GroupQuery::create()->findOneById((int)$groupID);
            if ($group !== null) {
                $listId = $group->getRoleListId();
                $roleIds = [];
                foreach ($memberships as $membership) {
                    $roleIds[] = $membership->getRoleId();
                }
                $roleOptions = ListOptionQuery::create()
                    ->filterById($listId)
                    ->filterByOptionId(array_unique($roleIds))
                    ->find();
                foreach ($roleOptions as $option) {
                    $roleNameMap[$option->getOptionId()] = $option->getOptionName();
                }
            }
        }

        $members = [];
        foreach ($memberships as $membership) {
            $person = $membership->getPerson();
            if ($person !== null) {
                $members[] = [
                    'per_ID' => $person->getId(),
                    'displayName' => $person->getFullName(),
                    'groupRole' => $roleNameMap[$membership->getRoleId()] ?? '',
                ];
            }
        }

        return $members;
    }
}
