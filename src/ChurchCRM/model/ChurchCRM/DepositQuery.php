<?php

namespace ChurchCRM\model\ChurchCRM;

use ChurchCRM\model\ChurchCRM\Base\DepositQuery as BaseDepositQuery;
use ChurchCRM\model\ChurchCRM\Map\PledgeTableMap;
use Propel\Runtime\Connection\ConnectionInterface;

/**
 * Skeleton subclass for performing query and update operations on the 'deposit_dep' table.
 *
 *
 *
 * You should add additional methods to this class to meet the
 * application requirements.  This class will only be generated as
 * long as it does not already exist in the output directory.
 */
class DepositQuery extends BaseDepositQuery
{
    public function preSelect(ConnectionInterface $con): void
    {
        $this->joinPledge();
        $this->addJoinCondition('Pledge', PledgeTableMap::COL_PLG_PLEDGEORPAYMENT . ' = ?', Pledge::TYPE_PAYMENT, null, \PDO::PARAM_STR);
        $this->groupBy('Deposit.Id');
        $this->addAsColumn('totalAmount', 'SUM(' . PledgeTableMap::COL_PLG_AMOUNT . ')');
        parent::preSelect($con);
    }
}
