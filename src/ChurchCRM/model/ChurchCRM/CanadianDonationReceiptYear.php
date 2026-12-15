<?php

namespace ChurchCRM\model\ChurchCRM;

use ChurchCRM\model\ChurchCRM\Base\CanadianDonationReceiptYear as BaseCanadianDonationReceiptYear;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Exception\PropelException;

class CanadianDonationReceiptYear extends BaseCanadianDonationReceiptYear
{
    public function preDelete(?ConnectionInterface $con = null): bool
    {
        throw new PropelException('A reconciled receipt year stays reconciled');
    }
}
