<?php

/**
 * MIT License. This file is part of the Propel package.
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChurchCRM\model\ChurchCRM;

use ChurchCRM\model\ChurchCRM\Base\PaddleNum as BasePaddleNum;
use ChurchCRM\model\ChurchCRM\Map\PaddleNumTableMap;
use ChurchCRM\Service\FundRaiserService;
use Propel\Runtime\Connection\ConnectionInterface;

/**
 * Skeleton subclass for representing a row from the 'paddlenum_pn' table.
 *
 *
 *
 * You should add additional methods to this class to meet the
 * application requirements.  This class will only be generated as
 * long as it does not already exist in the output directory.
 */
class PaddleNum extends BasePaddleNum
{
    /**
     * Holds the fundraiser's row for the rest of the save, so a delete of that
     * fundraiser waits for this paddle number and then sees it.
     */
    public function preSave(?ConnectionInterface $con = null): bool
    {
        if ($this->isNew() || $this->isColumnModified(PaddleNumTableMap::COL_PN_FR_ID)) {
            FundRaiserService::lockForItemWrite((int) $this->getPnFrId(), $con);
        }

        return parent::preSave($con);
    }
}
