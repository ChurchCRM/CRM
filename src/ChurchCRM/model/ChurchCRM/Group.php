<?php

namespace ChurchCRM\model\ChurchCRM;

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\dto\Cart;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\Base\Group as BaseGroup;
use ChurchCRM\model\ChurchCRM\Map\GroupTableMap;
use ChurchCRM\model\ChurchCRM\Map\ListOptionTableMap;
use ChurchCRM\Service\AuthService;
use ChurchCRM\Volunteer\Service\VolunteerClassLinkService;
use ChurchCRM\Volunteer\Service\VolunteerPoolWriter;
use Exception;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Map\TableMap;

/**
 * Skeleton subclass for representing a row from the 'group_grp' table.
 *
 *
 *
 * You should add additional methods to this class to meet the
 * application requirements.  This class will only be generated as
 * long as it does not already exist in the output directory.
 */
class Group extends BaseGroup
{
    protected $typeSundaySchool = 4;

    public function isSundaySchool(): bool
    {
        return $this->getType() == $this->typeSundaySchool;
    }

    /** @return string[] the roles a new group of this type starts with */
    public function defaultRoleNames(): array
    {
        return $this->isSundaySchool() ? ['Teacher', 'Student'] : ['Member'];
    }

    public function makeSundaySchool(): void
    {
        $this->setType($this->typeSundaySchool);
    }

    /**
     * The `bManageGroups` gate, plus the one Volunteer v2 exception (D19).
     *
     * A ministry's pool written inside a V2 service's managed write is allowed first: the
     * service has authorized it already, and the write may run with nobody signed in, as
     * the upgrade that converts Volunteer Opportunities does. Otherwise the V1 answer is
     * asked and returns immediately when it is yes, so a group with no ministry takes the
     * path it always took, with no extra query and the same thrown 401 when it is refused.
     *
     * Only a caller V1 would have refused reaches the last question, and only a group
     * that IS a ministry's volunteer pool can answer it yes: its coordinator, a global
     * volunteer manager or an administrator.
     */
    private function assertGroupWritable(): void
    {
        if ($this->getMinistryId() !== null && VolunteerPoolWriter::isManagedWriteOpen()) {
            return;
        }

        if (AuthService::hasUserGroupMembership('bManageGroups')) {
            return;
        }

        if ($this->isDefaultRoleOnlyChangeByGroupRolesEditor()) {
            return;
        }

        if ($this->isWritableBySundaySchoolTeacher()) {
            return;
        }

        if (VolunteerPoolWriter::mayWriteMinistryGroup($this->getMinistryId() === null ? null : (int) $this->getMinistryId())) {
            return;
        }

        // Unchanged V1 behaviour, including the message and the 401 code.
        AuthService::requireUserGroupMembership('bManageGroups');
    }

    /**
     * A login with sundayschool.manage (without groups.manage) may create, edit and delete
     * Sunday School classes, and may never touch another group or change a group's type
     * between Sunday School and another type.
     */
    private function isWritableBySundaySchoolTeacher(): bool
    {
        if (!$this->isSundaySchool()) {
            return false;
        }

        try {
            $user = AuthenticationManager::getCurrentUser();
        } catch (\Throwable) {
            return false;
        }

        if (!$user->canManageSundaySchool()) {
            return false;
        }

        if (!$this->isNew() && $this->isColumnModified(GroupTableMap::COL_GRP_TYPE)) {
            $storedType = GroupQuery::create()
                ->filterById((int) $this->getId())
                ->select(['Type'])
                ->findOne();
            if ((int) $storedType !== $this->typeSundaySchool) {
                return false;
            }
        }

        return true;
    }

    /**
     * The Group Member Roles Editor (#13818) may change a group's default role and nothing
     * else: an existing group whose only modified column is grp_DefaultRole, saved by an
     * administrator or a login with groups.roles.manage. Every other change keeps the gate above.
     */
    private function isDefaultRoleOnlyChangeByGroupRolesEditor(): bool
    {
        if ($this->isNew() || $this->getModifiedColumns() !== [GroupTableMap::COL_GRP_DEFAULTROLE]) {
            return false;
        }

        try {
            $user = AuthenticationManager::getCurrentUser();
        } catch (\Throwable) {
            return false;
        }

        return $user->isAdmin() || $user->canManageGroupRoles();
    }

    public function preSave(?ConnectionInterface $con = null): bool
    {
        $this->assertGroupWritable();
        parent::preSave($con);

        return true;
    }

    public function preUpdate(?ConnectionInterface $con = null): bool
    {
        $this->assertGroupWritable();
        parent::preUpdate($con);

        return true;
    }

    /**
     * Deleting a ministry's volunteer pool group is NOT a coordinator's to do.
     *
     * D19: the group is created with the ministry and removed with it, so the only path
     * that may delete one is `VolunteerMinistryService::deleteMinistry()`, which opens the
     * managed-write context. Everything else — the Groups module, the API, an
     * administrator — is refused here, which is what makes the 409 the `/api/groups`
     * route answers a statement about the model rather than a UI convention.
     */
    public function preDelete(?ConnectionInterface $con = null): bool
    {
        if ($this->getMinistryId() !== null && !VolunteerPoolWriter::isManagedWriteOpen()) {
            throw new Exception(
                gettext("This group is a volunteer ministry's pool and is deleted with the ministry"),
                409
            );
        }

        $this->assertGroupWritable();
        parent::preDelete($con);

        return true;
    }

    public function postDelete(?ConnectionInterface $con = null): void
    {
        VolunteerClassLinkService::forgetLinkedTeams();
        parent::postDelete($con);
    }

    public function preInsert(?ConnectionInterface $con = null): bool
    {
        $this->assertGroupWritable();
        $defaultRole = 1;
        if ($this->isSundaySchool()) {
            $defaultRole = 2;
        }
        // List IDs 0-9 are reserved for permanent lists such as the grades (6).
        // Select only the aggregate so MySQL's ONLY_FULL_GROUP_BY accepts the query.
        $maxListId = ListOptionQuery::create()
            ->withColumn('MAX(' . ListOptionTableMap::COL_LST_ID . ')', 'newListId')
            ->select(['newListId'])
            ->findOne($con);
        $newListID = max(10, (int) $maxListId + 1);
        $this->setRoleListId($newListID);
        $this->setDefaultRole($defaultRole);
        parent::preInsert($con);

        return true;
    }

    public function postInsert(?ConnectionInterface $con = null): void
    {
        $i = 1;
        foreach ($this->defaultRoleNames() as $option) {
            $listOption = new ListOption();
            $listOption->setId($this->getRoleListId());
            $listOption->setOptionId($i);
            $listOption->setOptionSequence($i);
            $listOption->setOptionName($option);
            // The lazy getter would query a column that does not exist yet during an upgrade.
            $listOption->setImportBatchId($this->import_batch_id);
            $listOption->save($con);
            $i++;
        }

        parent::postInsert($con);
    }

    public function checkAgainstCart(): bool
    {
        $personIds = [];
        foreach ($this->getPerson2group2roleP2g2rsJoinPerson() as $groupMembership) {
            $personIds[] = $groupMembership->getPersonId();
        }

        return Cart::hasAllPeople($personIds);
    }

    public static function getViewURIForId(int $id, bool $sundaySchool = false): string
    {
        $path = $sundaySchool && SystemConfig::getBooleanValue('bEnabledSundaySchool') ? '/groups/sundayschool/class/' : '/groups/view/';

        return SystemURLs::getRootPath() . $path . $id;
    }

    public function getViewURI(): string
    {
        return self::getViewURIForId((int) $this->getId(), $this->isSundaySchool());
    }

    // Lazy columns would otherwise cost one query per row in list responses.
    public function toArray(string $keyType = TableMap::TYPE_PHPNAME, bool $includeLazyLoadColumns = true, array $alreadyDumpedObjects = [], bool $includeForeignObjects = false): array
    {
        return parent::toArray($keyType, false, $alreadyDumpedObjects, $includeForeignObjects);
    }
}
