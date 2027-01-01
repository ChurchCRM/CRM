<?php

namespace ChurchCRM\model\ChurchCRM;

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\model\ChurchCRM\Base\Person2group2roleP2g2r as BasePerson2group2roleP2g2r;
use ChurchCRM\model\ChurchCRM\Map\Person2group2roleP2g2rTableMap;
use ChurchCRM\Service\AuthService;
use ChurchCRM\Volunteer\Service\VolunteerClassLinkService;
use ChurchCRM\Volunteer\Service\VolunteerPoolWriter;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Map\TableMap;

/**
 * Skeleton subclass for representing a row from the 'person2group2role_p2g2r' table.
 *
 *
 *
 * You should add additional methods to this class to meet the
 * application requirements.  This class will only be generated as
 * long as it does not already exist in the output directory.
 */
class Person2group2roleP2g2r extends BasePerson2group2roleP2g2r
{
    /**
     * The `bManageGroups` gate, plus the one Volunteer v2 exception (D19).
     *
     * Same shape as `Group::assertGroupWritable()`. Inside a V2 service's managed write the
     * group decides, with nobody signed in needed: the service has authorized the write
     * already, and it may run during an upgrade. Otherwise the V1 answer is asked first and
     * wins immediately, so a membership row in an ordinary group takes the path it always
     * took — no ministry lookup, no extra query, the same 401.
     *
     * Only when V1 says no is the group loaded to see whether it is a ministry's volunteer
     * pool. Unlike `Group`, membership writes have NO extra rule for delete: adding and
     * removing pool members is exactly what a coordinator and the "I'd like to help"
     * action are allowed to do, and is what the Groups module keeps doing for anyone with
     * Manage Groups.
     */
    private function assertMembershipWritable(): void
    {
        if (!VolunteerPoolWriter::isManagedWriteOpen() && AuthService::hasUserGroupMembership('bManageGroups')) {
            return;
        }

        $group = $this->getGroupId() === null ? null : $this->getGroup();
        $ministryId = $group === null || $group->getMinistryId() === null
            ? null
            : (int) $group->getMinistryId();

        if (VolunteerPoolWriter::mayWriteMinistryGroup($ministryId)) {
            return;
        }

        if ($group !== null && VolunteerPoolWriter::mayWriteLinkedClass((int) $group->getId())) {
            return;
        }

        if ($group !== null && $group->isSundaySchool()) {
            try {
                if (AuthenticationManager::getCurrentUser()->canManageSundaySchool()) {
                    return;
                }
            } catch (\Throwable) {
                // Fall through to the standard bManageGroups refusal.
            }
        }

        // Unchanged V1 behaviour, including the message and the 401 code.
        AuthService::requireUserGroupMembership('bManageGroups');
    }

    /**
     * D23 (c): the Teacher role of a class linked to a volunteer team
     * is written by V2 alone — for everyone, Manage Groups or not. Asked after the
     * permission check, so a caller who may not write the group learns nothing more.
     */
    private function assertTeacherRoleUnlocked(?int $fromRoleId, ?int $toRoleId): void
    {
        if ($this->getGroupId() === null) {
            return;
        }

        $conflict = VolunteerClassLinkService::findTeacherWriteConflict((int) $this->getGroupId(), $fromRoleId, $toRoleId);
        if ($conflict !== null) {
            throw $conflict;
        }
    }

    /** The role this row holds in the database, before the pending update. */
    private function storedRoleId(): ?int
    {
        $stored = Person2group2roleP2g2rQuery::create()
            ->filterByPersonId($this->getPersonId())
            ->filterByGroupId($this->getGroupId())
            ->select(['RoleId'])
            ->findOne();

        return $stored === null ? null : (int) $stored;
    }

    public function preSave(?ConnectionInterface $con = null): bool
    {
        $this->assertMembershipWritable();
        parent::preSave($con);

        return true;
    }

    public function preUpdate(?ConnectionInterface $con = null): bool
    {
        $this->assertMembershipWritable();
        if ($this->isColumnModified(Person2group2roleP2g2rTableMap::COL_P2G2R_RLE_ID)) {
            $this->assertTeacherRoleUnlocked($this->storedRoleId(), (int) $this->getRoleId());
        }
        parent::preUpdate($con);

        return true;
    }

    public function preDelete(?ConnectionInterface $con = null): bool
    {
        $this->assertMembershipWritable();
        $this->assertTeacherRoleUnlocked((int) $this->getRoleId(), null);
        parent::preDelete($con);

        return true;
    }

    public function preInsert(?ConnectionInterface $con = null): bool
    {
        $this->assertMembershipWritable();
        $this->assertTeacherRoleUnlocked(null, (int) $this->getRoleId());
        parent::preInsert($con);

        return true;
    }

    // Lazy columns would otherwise cost one query per row in list responses.
    public function toArray(string $keyType = TableMap::TYPE_PHPNAME, bool $includeLazyLoadColumns = true, array $alreadyDumpedObjects = [], bool $includeForeignObjects = false): array
    {
        return parent::toArray($keyType, false, $alreadyDumpedObjects, $includeForeignObjects);
    }
}
