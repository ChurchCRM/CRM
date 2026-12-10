<?php

namespace ChurchCRM\model\ChurchCRM;

use ChurchCRM\model\ChurchCRM\Base\CanadianDonationReceiptSource as BaseCanadianDonationReceiptSource;
use ChurchCRM\model\ChurchCRM\Map\CanadianDonationReceiptSourceTableMap as Map;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Exception\PropelException;

/**
 * A payment a Canadian receipt covers. Only the active marker changes, when its
 * receipt becomes active or is cancelled; the coverage history stays.
 */
class CanadianDonationReceiptSource extends BaseCanadianDonationReceiptSource
{
    public function preUpdate(?ConnectionInterface $con = null): bool
    {
        if ($this->getModifiedColumns() !== [Map::COL_CDRS_ACTIVEPLGID]
            || ($this->getActivePledgeId() !== null && $this->getActivePledgeId() !== $this->getPledgeId())) {
            throw new PropelException('Receipt coverage rows only switch between active and inactive');
        }

        return true;
    }

    public function preDelete(?ConnectionInterface $con = null): bool
    {
        throw new PropelException('Receipt coverage history is never deleted');
    }
}
