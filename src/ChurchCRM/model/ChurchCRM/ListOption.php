<?php

namespace ChurchCRM\model\ChurchCRM;

use ChurchCRM\model\ChurchCRM\Base\ListOption as BaseListOption;
use ChurchCRM\Volunteer\Service\VolunteerClassLinkService;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Map\TableMap;

/**
 * Skeleton subclass for representing a row from the 'list_lst' table.
 *
 *
 *
 * You should add additional methods to this class to meet the
 * application requirements.  This class will only be generated as
 * long as it does not already exist in the output directory.
 */
class ListOption extends BaseListOption
{
    private ?int $persistedListId = null;
    private bool $listIdTracked = false;

    public function setId($v)
    {
        parent::setId($v);
        if (!$this->listIdTracked) {
            $this->persistedListId = $this->getId();
            $this->listIdTracked = true;
        }

        return $this;
    }

    public function postSave(?ConnectionInterface $con = null): void
    {
        $listId = $this->getId();
        $previousListId = $this->persistedListId;
        if ($listId !== null) {
            VolunteerClassLinkService::forgetTeacherRoles((int) $listId);
        }
        if ($previousListId !== null && $previousListId !== $listId) {
            VolunteerClassLinkService::forgetTeacherRoles($previousListId);
        }
        $this->persistedListId = $listId === null ? null : (int) $listId;
        parent::postSave($con);
    }

    public function postDelete(?ConnectionInterface $con = null): void
    {
        $listId = $this->getId();
        if ($listId !== null) {
            VolunteerClassLinkService::forgetTeacherRoles((int) $listId);
        }
        if ($this->persistedListId !== null && $this->persistedListId !== $listId) {
            VolunteerClassLinkService::forgetTeacherRoles($this->persistedListId);
        }
        $this->persistedListId = null;
        $this->listIdTracked = false;
        parent::postDelete($con);
    }

    // Lazy columns would otherwise cost one query per row in list responses.
    public function toArray(string $keyType = TableMap::TYPE_PHPNAME, bool $includeLazyLoadColumns = true, array $alreadyDumpedObjects = [], bool $includeForeignObjects = false): array
    {
        return parent::toArray($keyType, false, $alreadyDumpedObjects, $includeForeignObjects);
    }
}
