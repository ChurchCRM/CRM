<?php

namespace ChurchCRM\model\ChurchCRM;

use ChurchCRM\model\ChurchCRM\Base\CanadianDonationReceiptEvent as BaseCanadianDonationReceiptEvent;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Exception\PropelException;

class CanadianDonationReceiptEvent extends BaseCanadianDonationReceiptEvent
{
    public function preUpdate(?ConnectionInterface $con = null): bool
    {
        throw new PropelException('The Canadian receipt event log is append-only');
    }

    public function preDelete(?ConnectionInterface $con = null): bool
    {
        throw new PropelException('The Canadian receipt event log is append-only');
    }
}
