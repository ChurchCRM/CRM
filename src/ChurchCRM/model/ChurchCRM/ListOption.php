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
    public function postSave(?ConnectionInterface $con = null): void
    {
        VolunteerClassLinkService::forgetTeacherRoles();
        parent::postSave($con);
    }

    public function postDelete(?ConnectionInterface $con = null): void
    {
        VolunteerClassLinkService::forgetTeacherRoles();
        parent::postDelete($con);
    }

    // Lazy columns would otherwise cost one query per row in list responses.
    public function toArray(string $keyType = TableMap::TYPE_PHPNAME, bool $includeLazyLoadColumns = true, array $alreadyDumpedObjects = [], bool $includeForeignObjects = false): array
    {
        return parent::toArray($keyType, false, $alreadyDumpedObjects, $includeForeignObjects);
    }
}
