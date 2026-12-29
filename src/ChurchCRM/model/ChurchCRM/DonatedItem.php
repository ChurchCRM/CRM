<?php

namespace ChurchCRM\model\ChurchCRM;

use ChurchCRM\model\ChurchCRM\Base\DonatedItem as BaseDonatedItem;
use ChurchCRM\model\ChurchCRM\Map\DonatedItemTableMap;
use ChurchCRM\Service\FundRaiserService;
use Propel\Runtime\Connection\ConnectionInterface;

class DonatedItem extends BaseDonatedItem
{
    /**
     * Holds the fundraiser's row for the rest of the save, so a delete of that
     * fundraiser waits for this item and then sees it.
     */
    public function preSave(?ConnectionInterface $con = null): bool
    {
        if ($this->isNew() || $this->isColumnModified(DonatedItemTableMap::COL_DI_FR_ID)) {
            FundRaiserService::lockForItemWrite((int) $this->getFrId(), $con);
        }

        return parent::preSave($con);
    }
}
